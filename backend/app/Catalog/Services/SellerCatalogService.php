<?php

namespace App\Catalog\Services;

use App\Catalog\PhotoRead\PackReadService;
use App\Enums\BrandStatus;
use App\Enums\FoodMark;
use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\VariantQcStatus;
use App\Http\Resources\Api\V1\SellerListingResource;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CustomerOrder;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\Vertical;
use App\Services\ProductBuyBoxService;
use App\Services\UpidGenerator;
use App\Services\VariantKeyNormalizer;
use App\Stores\Services\SellerStoreSelection;
use App\Stores\Tenancy\MerchantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SellerCatalogService
{
    public function __construct(
        private readonly ProductBuyBoxService $buyBox,
        private readonly SellerStoreSelection $stores,
    ) {}

    /** @return array<string, mixed> */
    public function dashboard(SellerProfile $seller): array
    {
        $store = $this->stores->require($seller->id);
        $listings = Listing::query()->where('seller_profile_id', $seller->id)->where('store_id', $store->id);

        return [
            'storeName' => $store->name,
            'activeListings' => (clone $listings)->where('status', ListingStatus::Active)->count(),
            'pausedListings' => (clone $listings)->where('status', ListingStatus::Inactive)->whereNotNull('paused_at')->count(),
            'lowStockCount' => (clone $listings)->where('status', ListingStatus::Active)->whereBetween('stock', [1, 5])->count(),
            'outOfStockCount' => (clone $listings)->where('status', ListingStatus::Active)->where('stock', '<=', 0)->count(),
            'appOrdersCount' => CustomerOrder::query()->where('merchant_id', $seller->id)->where('store_id', $store->id)->count(),
        ];
    }

    /** @return CursorPaginator<int, Listing> */
    public function products(SellerProfile $seller, string $q, string $filter, ?string $encodedCursor): CursorPaginator
    {
        $cursor = is_string($encodedCursor) && strlen($encodedCursor) <= 512 ? Cursor::fromEncoded($encodedCursor) : null;

        return Listing::query()
            ->where('seller_profile_id', $seller->id)
            ->where('store_id', $this->stores->require($seller->id)->id)
            ->with([
                'photos',
                'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
            ])
            ->when($filter === 'active', fn (Builder $query) => $query->where('status', ListingStatus::Active))
            ->when($filter === 'low_stock', fn (Builder $query) => $query->where('status', ListingStatus::Active)->whereBetween('stock', [1, 5]))
            ->when($filter === 'out_of_stock', fn (Builder $query) => $query->where('status', ListingStatus::Active)->where('stock', '<=', 0))
            ->when($filter === 'paused', fn (Builder $query) => $query->where('status', ListingStatus::Inactive)->whereNotNull('paused_at'))
            ->when($q !== '', function (Builder $query) use ($q): void {
                $query->where(function (Builder $sub) use ($q): void {
                    $sub->where('sku', 'like', "%{$q}%")
                        ->orWhereHas('variant', fn (Builder $v) => $v->where('barcode', 'like', "%{$q}%"))
                        ->orWhereHas('variant.product', fn (Builder $p) => $p->where('title', 'like', "%{$q}%"));
                });
            })
            ->orderByDesc('id')
            ->cursorPaginate(24, ['*'], 'cursor', $cursor);
    }

    /** @return array<string, mixed> */
    public function barcode(SellerProfile $seller, string $code): array
    {
        $store = $this->stores->require($seller->id);
        $barcode = trim($code);

        $variants = ProductVariant::query()
            ->where('barcode', $barcode)
            ->with([
                'product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
            ])
            ->orderByDesc('id')
            ->get();

        // Prefer active/pending variants over rejected ones so a new submission supersedes an old rejected entry.
        $variant = $variants->first(
            fn (ProductVariant $v) => $v->qc_status !== VariantQcStatus::Rejected && $v->product->qc_status !== ProductQcStatus::Rejected,
        ) ?? $variants->first();

        if (! $variant) {
            return [
                'barcode' => $barcode,
                'state' => 'none',
                'mine' => false,
                'listing' => null,
                'catalogProduct' => null,
                'missingDetails' => [],
                'rejectionReason' => null,
            ];
        }

        $product = $variant->product;
        $mine = $product->created_by === $seller->id;

        if ($product->qc_status === ProductQcStatus::Rejected || $variant->qc_status === VariantQcStatus::Rejected) {
            $state = 'rejected';
        } elseif ($product->qc_status === ProductQcStatus::Approved && $variant->qc_status === VariantQcStatus::Approved) {
            $state = 'approved';
        } else {
            $state = 'pending';
        }

        // Another seller treats a rejected barcode as new: the rejected entry stops holding the barcode.
        if ($state === 'rejected' && ! $mine) {
            return [
                'barcode' => $barcode,
                'state' => 'rejected',
                'mine' => false,
                'listing' => null,
                'catalogProduct' => null,
                'missingDetails' => [],
                'rejectionReason' => null,
            ];
        }

        $listing = Listing::query()
            ->where('seller_profile_id', $seller->id)
            ->where('store_id', $store->id)
            ->where('product_variant_id', $variant->id)
            ->with([
                'photos',
                'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
            ])
            ->first();

        /** @var ProductImage|null $photo */
        $photo = $product->images->firstWhere('is_primary', true) ?? $product->images->first();
        $imgUrl = $photo?->url() ?? asset('catalog-placeholder.png');
        $thumbUrl = $photo?->url(320) ?? $imgUrl;

        return [
            'barcode' => $barcode,
            'state' => $state,
            'mine' => $mine,
            'listing' => $listing ? (new SellerListingResource($listing))->resolve() : null,
            'catalogProduct' => [
                'productId' => (string) $product->id,
                'variantId' => (string) $variant->id,
                'title' => (string) $product->title,
                'variantLabel' => NetQuantityUnit::shopperLabel($variant->net_quantity ?? $product->net_quantity, $variant->net_quantity_unit ?? $product->net_quantity_unit) ?? '1 piece',
                'image' => ['url' => $imgUrl, 'thumbUrl' => $thumbUrl, 'alt' => (string) $product->title],
            ],
            'missingDetails' => $mine ? array_values($product->missingDeclarations()) : [],
            'rejectionReason' => $mine && $state === 'rejected' ? ($product->qc_notes ?: $variant->qc_notes) : null,
        ];
    }

    /**
     * The shared catalogue a store lists from (docs/prompts/catalogue-templates.md, T1): every approved size of every
     * approved product, searched by name, brand or barcode, filtered by brand or category, each marked when this store
     * already sells it. The first page also carries brand and category counts for the search, for the filter chips.
     *
     * @return array{data: list<array<string, mixed>>, nextCursor: ?string, facets: ?array{brands: list<array{id: string, name: string, count: int}>, categories: list<array{id: string, name: string, count: int}>}}
     */
    public function catalogue(SellerProfile $seller, string $q, ?int $brandId, ?int $categoryId, ?string $encodedCursor): array
    {
        $store = $this->stores->require($seller->id);
        $cursor = is_string($encodedCursor) && strlen($encodedCursor) <= 512 ? Cursor::fromEncoded($encodedCursor) : null;
        $q = Str::limit(trim($q), 80, '');

        $searched = $this->catalogueQuery($q);
        $filtered = (clone $searched)
            ->when($brandId !== null, fn (Builder $v) => $v->whereHas('product', fn (Builder $p) => $p->where('brand_id', $brandId)))
            ->when($categoryId !== null, fn (Builder $v) => $v->whereHas(
                'product.vertical.category',
                fn (Builder $c) => $c->where(fn (Builder $either) => $either->where('categories.id', $categoryId)->orWhere('categories.parent_id', $categoryId)),
            ));

        $page = $filtered
            ->with([
                'product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
                'product.brand',
                'product.vertical.category.parent',
            ])
            // Across every store: only the highest printed MRP comes out (public, on the pack), never another store's
            // selling price or stock, so the merchant isolation scope is lifted for this one number
            ->withMax(['listings as mrp_hint' => fn (Builder $l) => $l->withoutGlobalScope(MerchantScope::class)->where('status', ListingStatus::Active)], 'mrp')
            ->orderBy('product_variants.id')
            ->cursorPaginate(24, ['product_variants.*'], 'cursor', $cursor);

        $variantIds = $page->getCollection()->pluck('id')->all();
        $listed = Listing::query()
            ->where('store_id', $store->id)
            ->whereIn('product_variant_id', $variantIds)
            ->pluck('id', 'product_variant_id');

        $items = array_values($page->getCollection()->map(function (ProductVariant $variant) use ($listed): array {
            $product = $variant->product;
            /** @var ProductImage|null $photo */
            $photo = $product->images->firstWhere('is_primary', true) ?? $product->images->first();
            $imgUrl = $photo?->url() ?? asset('catalog-placeholder.png');
            $category = $product->vertical?->category;
            $listingId = $listed->get($variant->id);
            $mrpHint = $variant->getAttribute('mrp_hint');

            return [
                'productId' => (string) $product->id,
                'variantId' => (string) $variant->id,
                'title' => (string) $product->title,
                'variantLabel' => NetQuantityUnit::shopperLabel($variant->net_quantity ?? $product->net_quantity, $variant->net_quantity_unit ?? $product->net_quantity_unit) ?? '1 piece',
                'brand' => $product->brand ? ['id' => (string) $product->brand->id, 'name' => (string) $product->brand->name] : null,
                'categoryName' => (string) ($category?->parent->name ?? $category->name ?? ''),
                'barcode' => $variant->barcode,
                'image' => ['url' => $imgUrl, 'thumbUrl' => $photo?->url(320) ?? $imgUrl, 'alt' => (string) $product->title],
                // The highest MRP stores list it at right now: a starting point for this store's own MRP
                'mrpHint' => is_numeric($mrpHint) ? (int) $mrpHint : null,
                'inStore' => $listingId !== null,
                'listingId' => $listingId !== null ? (string) $listingId : null,
            ];
        })->all());

        return [
            'data' => $items,
            'nextCursor' => $page->nextCursor()?->encode(),
            'facets' => $cursor === null ? $this->catalogueFacets($searched) : null,
        ];
    }

    /**
     * Approved sizes of approved products, matching every word of the search in the name or brand, or the barcode.
     *
     * @return Builder<ProductVariant>
     */
    private function catalogueQuery(string $q): Builder
    {
        $query = ProductVariant::query()
            ->where('product_variants.qc_status', VariantQcStatus::Approved)
            ->whereHas('product', fn (Builder $p) => $p->where('qc_status', ProductQcStatus::Approved));

        if ($q === '') {
            return $query;
        }

        if (preg_match('/^\d{6,14}$/', $q)) {
            return $query->where('product_variants.barcode', 'like', $q.'%');
        }

        foreach (preg_split('/\s+/', $q) ?: [] as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $query->where(fn (Builder $match) => $match
                ->whereHas('product', fn (Builder $p) => $p->where('title', 'like', $like))
                ->orWhereHas('product.brand', fn (Builder $b) => $b->where('name', 'like', $like)));
        }

        return $query;
    }

    /**
     * How many catalogue sizes each brand and each top category has for this search (before the chips filter it).
     *
     * @param  Builder<ProductVariant>  $searched
     * @return array{brands: list<array{id: string, name: string, count: int}>, categories: list<array{id: string, name: string, count: int}>}
     */
    private function catalogueFacets(Builder $searched): array
    {
        $brandCounts = (clone $searched)
            ->join('products as facet_products', 'facet_products.id', '=', 'product_variants.product_id')
            ->whereNotNull('facet_products.brand_id')
            ->groupBy('facet_products.brand_id')
            ->selectRaw('facet_products.brand_id as facet_id, count(*) as total')
            ->orderByDesc('total')
            ->limit(30)
            ->toBase()
            ->get();

        $categoryCounts = (clone $searched)
            ->join('products as facet_products', 'facet_products.id', '=', 'product_variants.product_id')
            ->join('verticals as facet_verticals', 'facet_verticals.id', '=', 'facet_products.vertical_id')
            ->join('categories as facet_categories', 'facet_categories.id', '=', 'facet_verticals.category_id')
            ->groupByRaw('COALESCE(facet_categories.parent_id, facet_categories.id)')
            ->selectRaw('COALESCE(facet_categories.parent_id, facet_categories.id) as facet_id, count(*) as total')
            ->orderByDesc('total')
            ->toBase()
            ->get();

        $brandNames = Brand::query()->whereIn('id', $brandCounts->pluck('facet_id'))->pluck('name', 'id');
        $categoryNames = Category::query()->whereIn('id', $categoryCounts->pluck('facet_id'))->pluck('name', 'id');

        return ['brands' => $this->facetRows($brandCounts, $brandNames), 'categories' => $this->facetRows($categoryCounts, $categoryNames)];
    }

    /**
     * Count rows (facet_id, total) with their names; rows whose name is gone are left out.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @param  Collection<array-key, mixed>  $names
     * @return list<array{id: string, name: string, count: int}>
     */
    private function facetRows(Collection $rows, Collection $names): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ($names->has($row->facet_id)) {
                $out[] = ['id' => (string) $row->facet_id, 'name' => (string) $names->get($row->facet_id), 'count' => (int) $row->total];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $data */
    public function updateListing(SellerProfile $seller, string $id, array $data): ?Listing
    {
        $store = $this->stores->require($seller->id);
        $listing = ctype_digit($id)
            ? Listing::query()->where('seller_profile_id', $seller->id)->where('store_id', $store->id)->find((int) $id)
            : null;

        if (! $listing) {
            return null;
        }

        $nextMrp = array_key_exists('mrp', $data) ? (int) $data['mrp'] : $listing->mrp;
        $nextPrice = array_key_exists('price', $data) ? (int) $data['price'] : $listing->selling_price;
        if ($nextPrice > $nextMrp) {
            throw new HttpResponseException(response()->json([
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'Selling price cannot exceed MRP.',
                    'fields' => ['price' => ['Selling price cannot exceed MRP.']],
                ],
            ], 422));
        }

        DB::transaction(function () use ($data, $listing, $nextMrp, $nextPrice): void {
            $updates = [
                'mrp' => $nextMrp,
                'selling_price' => $nextPrice,
            ];
            if (array_key_exists('stock', $data)) {
                $updates['stock'] = (int) $data['stock'];
            }
            if (array_key_exists('status', $data)) {
                $isPaused = $data['status'] === 'paused';
                $updates['status'] = $isPaused ? ListingStatus::Inactive : ListingStatus::Active;
                $updates['paused_at'] = $isPaused ? now() : null;
            }
            if (array_key_exists('note', $data)) {
                $note = trim((string) ($data['note'] ?? ''));
                $updates['note'] = $note !== '' ? $note : null;
            }
            $listing->update($updates);
        });

        $listing->load([
            'photos',
            'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
        ]);

        $this->buyBox->refresh($listing->variant->product);

        return $listing;
    }

    /** @param list<UploadedFile> $files */
    public function uploadListingPhotos(SellerProfile $seller, string $id, array $files): Listing
    {
        $store = $this->stores->require($seller->id);
        $listing = ctype_digit($id)
            ? Listing::query()->where('seller_profile_id', $seller->id)->where('store_id', $store->id)->find((int) $id)
            : null;

        if (! $listing) {
            throw new HttpResponseException(response()->json([
                'error' => ['code' => 'not_found', 'message' => 'Listing not found.'],
            ], 404));
        }

        $existing = $listing->photos()->count();
        if ($existing + count($files) > 3) {
            $this->invalid('photos', 'You can add up to 3 store photos per listing.');
        }

        DB::transaction(function () use ($listing, $files): void {
            $nextSort = ((int) ListingPhoto::query()->where('listing_id', $listing->id)->max('sort_order')) + 1;
            foreach ($files as $i => $file) {
                $path = $file->store("listing-photos/{$listing->id}", 'public');
                if ($path === false) {
                    continue;
                }
                ListingPhoto::query()->create([
                    'listing_id' => $listing->id,
                    'path' => $path,
                    'sort_order' => $nextSort + $i,
                ]);
            }
        });

        return $listing->load([
            'photos',
            'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
        ]);
    }

    public function deleteListingPhoto(SellerProfile $seller, string $id, string $photoId): Listing
    {
        $store = $this->stores->require($seller->id);
        $listing = ctype_digit($id)
            ? Listing::query()->where('seller_profile_id', $seller->id)->where('store_id', $store->id)->find((int) $id)
            : null;

        $photo = $listing && ctype_digit($photoId)
            ? $listing->photos()->find((int) $photoId)
            : null;

        if (! $listing || ! $photo) {
            throw new HttpResponseException(response()->json([
                'error' => ['code' => 'not_found', 'message' => 'Photo not found.'],
            ], 404));
        }

        Storage::disk('public')->delete($photo->path);
        $photo->delete();

        return $listing->load([
            'photos',
            'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
        ]);
    }

    /** @return list<array{id: string, name: string, slug: string, categoryName: string, requiresFssai: bool}> */
    public function productTypes(): array
    {
        return array_values(Vertical::query()
            ->where('is_active', true)
            ->with('category')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Vertical $v) => [
                'id' => (string) $v->id,
                'name' => (string) $v->name,
                'slug' => (string) $v->slug,
                'categoryName' => (string) ($v->category->name ?: 'General'),
                'requiresFssai' => (bool) $v->requires_fssai,
            ])
            ->all());
    }

    /**
     * Lists an approved catalogue variant (found by barcode) in the selected store at the merchant's price and stock.
     * The shared product details stay as the catalogue has them.
     *
     * @param  array{variantId: string, mrp: int, price: int, stock: int, maxPerOrder?: int}  $data
     */
    public function addListing(SellerProfile $seller, array $data): Listing
    {
        $mrp = (int) $data['mrp'];
        $price = (int) $data['price'];
        if ($price > $mrp) {
            $this->invalid('price', 'Selling price cannot exceed MRP.');
        }

        $store = $this->stores->require($seller->id);
        $variant = ProductVariant::query()->with('product')->find((int) $data['variantId']);
        $listableVariant = $variant !== null && in_array($variant->qc_status, [VariantQcStatus::Approved, VariantQcStatus::QcPending], true);
        $listableProduct = $variant !== null && in_array($variant->product->qc_status, [ProductQcStatus::Approved, ProductQcStatus::QcPending], true);
        if (! $listableVariant || ! $listableProduct) {
            $this->invalid('variantId', 'This product is not available to list.');
        }

        $alreadyListed = Listing::query()->where('store_id', $store->id)->where('product_variant_id', $variant->id)->exists();
        if ($alreadyListed) {
            $this->invalid('variantId', 'This product is already in your store. Scan it to change price or stock.');
        }

        $listing = Listing::createOrRestore([
            'seller_profile_id' => $seller->id,
            'store_id' => $store->id,
            'product_variant_id' => $variant->id,
            'sku' => 'SPRYNT-'.$variant->upid.'-'.strtoupper(Str::random(4)),
            'mrp' => $mrp,
            'selling_price' => $price,
            'stock' => (int) $data['stock'],
            'max_per_order' => (int) ($data['maxPerOrder'] ?? 8),
            'status' => ListingStatus::Active,
            'paused_at' => null,
        ]);

        $listing->load([
            'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
        ]);
        $this->buyBox->refresh($listing->variant->product);

        return $listing;
    }

    private function invalid(string $field, string $message): never
    {
        throw new HttpResponseException(response()->json([
            'error' => ['code' => 'validation_failed', 'message' => $message, 'fields' => [$field => [$message]]],
        ], 422));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<UploadedFile>  $images
     */
    public function createProduct(SellerProfile $seller, array $data, array $images = []): Listing
    {
        $mrp = (int) $data['mrp'];
        $price = (int) $data['price'];
        if ($price > $mrp) {
            throw new HttpResponseException(response()->json([
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'Selling price cannot exceed MRP.',
                    'fields' => ['price' => ['Selling price cannot exceed MRP.']],
                ],
            ], 422));
        }

        // One barcode, one active/pending catalogue variant; rejected entries do not block new submissions
        $barcode = trim((string) ($data['barcode'] ?? '')) ?: null;
        $barcodeInUse = $barcode !== null && ProductVariant::query()
            ->where('barcode', $barcode)
            ->where('qc_status', '!=', VariantQcStatus::Rejected)
            ->whereHas('product', fn (Builder $p) => $p->where('qc_status', '!=', ProductQcStatus::Rejected))
            ->exists();
        if ($barcodeInUse) {
            throw new HttpResponseException(response()->json([
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'This barcode is already in the catalogue. Scan it to add it to your store.',
                    'fields' => ['barcode' => ['This barcode is already in the catalogue.']],
                ],
            ], 422));
        }

        // Snap to add: only this seller's own read, and only once
        $photoRead = null;
        $photoReadId = $data['photoReadId'] ?? null;
        if (is_string($photoReadId) && $photoReadId !== '') {
            $photoRead = app(PackReadService::class)->unusedRead($seller, (int) $photoReadId);
            if ($photoRead === null) {
                throw new HttpResponseException(response()->json([
                    'error' => [
                        'code' => 'validation_failed',
                        'message' => 'Those photos are no longer available. Take them again.',
                        'fields' => ['photoReadId' => ['Those photos are no longer available.']],
                    ],
                ], 422));
            }
        }

        $vertical = Vertical::query()->findOrFail((int) $data['verticalId']);
        $genericName = trim((string) ($data['genericName'] ?? '')) ?: $vertical->name;
        $unit = NetQuantityUnit::from((string) $data['netQuantityUnit']);
        $qty = (float) $data['netQuantity'];
        $packLabel = NetQuantityUnit::shopperLabel($qty, $unit) ?? ($qty.' '.$unit->value);

        $listing = DB::transaction(function () use ($data, $seller, $vertical, $genericName, $unit, $qty, $packLabel, $mrp, $price, $barcode, $photoRead, $images): Listing {
            // Release the barcode from any previously rejected variant so the DB unique index allows a fresh submission.
            if ($barcode !== null) {
                ProductVariant::query()
                    ->where('barcode', $barcode)
                    ->where(function (Builder $q): void {
                        $q->where('qc_status', VariantQcStatus::Rejected)
                            ->orWhereHas('product', fn (Builder $p) => $p->where('qc_status', ProductQcStatus::Rejected));
                    })
                    ->update(['barcode' => null]);
            }

            $brandName = trim((string) ($data['brandName'] ?? '')) ?: ($seller->store_name ?: brand_name().' Fresh');
            // A new brand waits for admin review like any other brand request
            $brand = Brand::query()->firstOrCreate(
                ['slug' => Str::slug($brandName)],
                ['name' => $brandName, 'status' => BrandStatus::Pending, 'requested_by' => $seller->id],
            );

            $title = trim((string) $data['title']);
            $slugBase = Str::slug($title) ?: 'product';
            $slug = Product::query()->where('slug', $slugBase)->exists()
                ? $slugBase.'-'.Str::lower(Str::random(4))
                : $slugBase;

            $foodMarkVal = $data['foodMark'] ?? null;
            $foodMark = is_string($foodMarkVal) && $foodMarkVal !== '' ? FoodMark::from($foodMarkVal) : null;

            $product = Product::query()->create([
                'vertical_id' => $vertical->id,
                'brand_id' => $brand->id,
                'title' => $title,
                'generic_name' => $genericName,
                'slug' => $slug,
                'description' => trim((string) ($data['description'] ?? '')) ?: $title,
                'highlights' => [$packLabel, $vertical->name],
                'specs' => [],
                'food_mark' => $foodMark,
                'net_quantity' => $qty,
                'net_quantity_unit' => $unit,
                // New products go to admin QC; only the creating merchant sees them until approved
                'created_by' => $seller->id,
                'qc_status' => ProductQcStatus::QcPending,
            ]);

            $attachedCount = 0;
            if ($photoRead !== null) {
                $onlyIndexes = array_key_exists('keepReadPhotoIndexes', $data)
                    ? array_values(array_map('intval', (array) $data['keepReadPhotoIndexes']))
                    : null;
                $attachedCount = app(PackReadService::class)->attach($photoRead, $product, ProductImageStatus::Live, $onlyIndexes);
            }

            foreach (array_slice($images, 0, max(0, 5 - $attachedCount)) as $file) {
                $path = $file->store('product-images', 'public');
                if ($path === false) {
                    continue;
                }
                $attachedCount++;
                ProductImage::query()->create([
                    'product_id' => $product->id,
                    'sort_order' => $attachedCount,
                    'path' => $path,
                    'is_primary' => false,
                    'status' => ProductImageStatus::Live,
                ]);
            }

            if ($attachedCount > 0) {
                $createdImages = $product->images()->orderBy('sort_order')->orderBy('id')->get();
                $primaryIdx = min(max(0, (int) ($data['primaryIndex'] ?? 0)), $createdImages->count() - 1);
                $primary = $createdImages->values()->get($primaryIdx);
                if ($primary !== null) {
                    ProductImage::query()->where('product_id', $product->id)->whereKeyNot($primary->id)->update(['is_primary' => false]);
                    ProductImage::query()->whereKey($primary->id)->update(['is_primary' => true]);
                }
            } else {
                ProductImage::query()->create([
                    'product_id' => $product->id,
                    'sort_order' => 1,
                    'path' => 'products/grocery-fresh-vegetables.png',
                    'is_primary' => true,
                    'status' => ProductImageStatus::Live,
                ]);
            }

            // No declaration is made up here: the merchant declares origin, manufacturer and licences before the
            // listing can sell (the listing stays off sale until QC approval and those declarations)

            $attrs = ['pack_size' => $packLabel];
            $variant = ProductVariant::query()->create([
                'product_id' => $product->id,
                'upid' => UpidGenerator::generate(),
                'variant_key' => VariantKeyNormalizer::normalize($attrs),
                'variant_attributes' => $attrs,
                'barcode' => $barcode,
                'net_quantity' => $qty,
                'net_quantity_unit' => $unit,
                'weight' => 0.5,
                'dimensions' => ['length' => 15, 'width' => 12, 'height' => 8],
                'qc_status' => VariantQcStatus::QcPending,
            ]);

            return Listing::query()->create([
                'seller_profile_id' => $seller->id,
                'product_variant_id' => $variant->id,
                'sku' => 'SPRYNT-M-'.$product->id.'-'.strtoupper(Str::random(4)),
                'mrp' => $mrp,
                'selling_price' => $price,
                'stock' => (int) $data['stock'],
                'max_per_order' => (int) ($data['maxPerOrder'] ?? 8),
                'status' => ListingStatus::Active,
            ]);
        });

        $listing->load([
            'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
        ]);

        $this->buyBox->refresh($listing->variant->product);

        return $listing;
    }

    public function showProduct(SellerProfile $seller, int $productId): Product
    {
        $product = Product::query()
            ->with(['brand', 'vertical', 'images'])
            ->find($productId);

        if (! $product) {
            throw new HttpResponseException(response()->json([
                'error' => ['code' => 'not_found', 'message' => 'Product not found.'],
            ], 404));
        }

        if ($product->created_by !== $seller->id) {
            throw new HttpResponseException(response()->json([
                'error' => ['code' => 'forbidden', 'message' => 'Only the merchant who submitted this product can edit its shared details.'],
            ], 403));
        }

        return $product;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<UploadedFile>  $newImages
     */
    public function updateProduct(SellerProfile $seller, int $productId, array $data, array $newImages = []): Product
    {
        $product = $this->showProduct($seller, $productId);

        $photoRead = null;
        $photoReadId = $data['photoReadId'] ?? null;
        if (is_string($photoReadId) && $photoReadId !== '') {
            $photoRead = app(PackReadService::class)->unusedRead($seller, (int) $photoReadId);
            if ($photoRead === null) {
                $this->invalid('photoReadId', 'Those photos are no longer available. Take them again.');
            }
        }

        DB::transaction(function () use ($seller, $product, $data, $newImages, $photoRead): void {
            $isApproved = $product->qc_status === ProductQcStatus::Approved;
            $hasPhotoChanges = false;

            $removeIds = array_values(array_filter(array_map('intval', (array) ($data['removeImageIds'] ?? []))));
            if ($removeIds !== []) {
                $toRemove = ProductImage::query()->where('product_id', $product->id)->whereIn('id', $removeIds)->get();
                foreach ($toRemove as $image) {
                    $hasPhotoChanges = true;
                    if ($isApproved) {
                        $image->update(['status' => ProductImageStatus::PendingRemove]);
                    } else {
                        $wasPrimary = $image->is_primary;
                        $image->delete();
                        if ($wasPrimary) {
                            $product->images()->where('status', ProductImageStatus::Live)->first()?->update(['is_primary' => true]);
                        }
                    }
                }
            }

            if ($newImages !== []) {
                $hasPrimary = $product->images()->where('status', ProductImageStatus::Live)->where('is_primary', true)->exists();
                $nextSort = ((int) $product->images()->max('sort_order')) + 1;
                foreach ($newImages as $i => $file) {
                    $path = $file->store('product-images', 'public');
                    if ($path === false) {
                        continue;
                    }
                    $hasPhotoChanges = true;
                    ProductImage::query()->create([
                        'product_id' => $product->id,
                        'path' => $path,
                        'sort_order' => $nextSort + $i,
                        'is_primary' => ! $isApproved && ! $hasPrimary && $i === 0,
                        'status' => $isApproved ? ProductImageStatus::PendingAdd : ProductImageStatus::Live,
                    ]);
                }
            }

            if ($photoRead !== null) {
                $hasPhotoChanges = true;
                app(PackReadService::class)->attach(
                    $photoRead,
                    $product,
                    $isApproved ? ProductImageStatus::PendingAdd : ProductImageStatus::Live,
                );
            }

            if (! $isApproved && ! empty($data['primaryImageId'])) {
                $primaryImage = $product->images()
                    ->where('status', ProductImageStatus::Live)
                    ->find((int) $data['primaryImageId']);
                if ($primaryImage !== null) {
                    ProductImage::query()->where('product_id', $product->id)->whereKeyNot($primaryImage->id)->update(['is_primary' => false]);
                    ProductImage::query()->whereKey($primaryImage->id)->update(['is_primary' => true]);
                }
            }

            $fields = [];
            if (array_key_exists('title', $data)) {
                $fields['title'] = trim((string) $data['title']);
            }
            if (array_key_exists('genericName', $data)) {
                $generic = trim((string) ($data['genericName'] ?? ''));
                $fields['generic_name'] = $generic !== '' ? $generic : $product->vertical->name;
            }
            if (array_key_exists('description', $data)) {
                $desc = trim((string) ($data['description'] ?? ''));
                if ($desc !== '') {
                    $fields['description'] = $desc;
                }
            }
            if (array_key_exists('brandName', $data)) {
                $brandName = trim((string) ($data['brandName'] ?? ''));
                if ($brandName !== '') {
                    $brand = Brand::query()->firstOrCreate(
                        ['slug' => Str::slug($brandName)],
                        ['name' => $brandName, 'status' => BrandStatus::Pending, 'requested_by' => $seller->id],
                    );
                    $fields['brand_id'] = $brand->id;
                }
            }
            if (array_key_exists('netQuantity', $data)) {
                $fields['net_quantity'] = (float) $data['netQuantity'];
            }
            if (array_key_exists('netQuantityUnit', $data)) {
                $fields['net_quantity_unit'] = (string) $data['netQuantityUnit'];
            }

            if ($isApproved) {
                // A veg / non-veg change on a live product waits for QC like the other shared details
                if (array_key_exists('foodMark', $data)) {
                    $foodMarkVal = $data['foodMark'];
                    $fields['food_mark'] = is_string($foodMarkVal) && $foodMarkVal !== '' ? FoodMark::from($foodMarkVal)->value : null;
                }
                $pending = [
                    ...(array) $product->pending_changes,
                    ...array_intersect_key($fields, array_flip(Product::PENDING_CHANGE_FIELDS)),
                ];
                if ($fields !== [] || $hasPhotoChanges) {
                    $product->update([
                        'pending_changes' => $pending !== [] ? $pending : $product->pending_changes,
                        'edit_pending' => true,
                        'edit_rejected_reason' => null,
                    ]);
                }
            } else {
                $updates = $fields;
                if (array_key_exists('net_quantity_unit', $updates)) {
                    $updates['net_quantity_unit'] = NetQuantityUnit::from((string) $updates['net_quantity_unit']);
                }
                if (array_key_exists('foodMark', $data)) {
                    $foodMarkVal = $data['foodMark'];
                    $updates['food_mark'] = is_string($foodMarkVal) && $foodMarkVal !== '' ? FoodMark::from($foodMarkVal) : null;
                }
                if ($product->qc_status === ProductQcStatus::Rejected || ! empty($data['resubmit'])) {
                    $updates['qc_status'] = ProductQcStatus::QcPending;
                    $updates['qc_notes'] = null;
                    $product->variants()
                        ->where('qc_status', VariantQcStatus::Rejected)
                        ->update(['qc_status' => VariantQcStatus::QcPending, 'qc_notes' => null]);
                }

                if ($updates !== []) {
                    $product->update($updates);
                }

                if (array_key_exists('net_quantity', $fields) || array_key_exists('net_quantity_unit', $fields)) {
                    $qty = (float) ($fields['net_quantity'] ?? $product->net_quantity ?? 1);
                    $unit = NetQuantityUnit::from((string) ($fields['net_quantity_unit'] ?? $product->net_quantity_unit->value));
                    $packLabel = NetQuantityUnit::shopperLabel($qty, $unit) ?? ($qty.' '.$unit->value);
                    $attrs = ['pack_size' => $packLabel];
                    $product->variants()->limit(1)->update([
                        'net_quantity' => $qty,
                        'net_quantity_unit' => $unit->value,
                        'variant_attributes' => $attrs,
                        'variant_key' => VariantKeyNormalizer::normalize($attrs),
                    ]);
                }
            }

            $product->flagNeedsUpdate();
        });

        return $product->fresh(['brand', 'vertical', 'images']) ?? $product;
    }
}
