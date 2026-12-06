<?php

namespace App\Catalog\Services;

use App\Enums\BrandStatus;
use App\Enums\FoodMark;
use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\VariantQcStatus;
use App\Http\Resources\Api\V1\SellerListingResource;
use App\Models\Brand;
use App\Models\CustomerOrder;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\Vertical;
use App\Services\ProductBuyBoxService;
use App\Services\UpidGenerator;
use App\Services\VariantKeyNormalizer;
use App\Stores\Services\SellerStoreSelection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Facades\DB;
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

        $variant = ProductVariant::query()
            ->where('barcode', $barcode)
            ->with([
                'product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
            ])
            ->first();

        if (! $variant) {
            return [
                'barcode' => $barcode,
                'listing' => null,
                'catalogProduct' => null,
            ];
        }

        $listing = Listing::query()
            ->where('seller_profile_id', $seller->id)
            ->where('store_id', $store->id)
            ->where('product_variant_id', $variant->id)
            ->with([
                'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
            ])
            ->first();

        $product = $variant->product;
        /** @var ProductImage|null $photo */
        $photo = $product->images->firstWhere('is_primary', true) ?? $product->images->first();
        $imgUrl = $photo?->url() ?? asset('catalog-placeholder.png');
        $thumbUrl = $photo?->url(320) ?? $imgUrl;

        return [
            'barcode' => $barcode,
            'listing' => $listing ? (new SellerListingResource($listing))->resolve() : null,
            'catalogProduct' => $product->qc_status === ProductQcStatus::Approved && $variant->qc_status === VariantQcStatus::Approved
                ? [
                    'productId' => (string) $product->id,
                    'variantId' => (string) $variant->id,
                    'title' => (string) $product->title,
                    'variantLabel' => NetQuantityUnit::shopperLabel($variant->net_quantity ?? $product->net_quantity, $variant->net_quantity_unit ?? $product->net_quantity_unit) ?? '1 piece',
                    'image' => ['url' => $imgUrl, 'thumbUrl' => $thumbUrl, 'alt' => (string) $product->title],
                ]
                : null,
        ];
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
            $listing->update($updates);
        });

        $listing->load([
            'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
        ]);

        $this->buyBox->refresh($listing->variant->product);

        return $listing;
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
        if (! $variant || $variant->qc_status !== VariantQcStatus::Approved || $variant->product->qc_status !== ProductQcStatus::Approved) {
            $this->invalid('variantId', 'This product is not available to list yet.');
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

    /** @param array<string, mixed> $data */
    public function createProduct(SellerProfile $seller, array $data): Listing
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

        // One barcode, one catalogue variant: an existing one is listed through the barcode lookup instead
        $barcode = trim((string) ($data['barcode'] ?? '')) ?: null;
        if ($barcode !== null && ProductVariant::query()->where('barcode', $barcode)->exists()) {
            throw new HttpResponseException(response()->json([
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'This barcode is already in the catalogue. Scan it to add it to your store.',
                    'fields' => ['barcode' => ['This barcode is already in the catalogue.']],
                ],
            ], 422));
        }

        $vertical = Vertical::query()->findOrFail((int) $data['verticalId']);
        $unit = NetQuantityUnit::from((string) $data['netQuantityUnit']);
        $qty = (float) $data['netQuantity'];
        $packLabel = NetQuantityUnit::shopperLabel($qty, $unit) ?? ($qty.' '.$unit->value);

        $listing = DB::transaction(function () use ($data, $seller, $vertical, $unit, $qty, $packLabel, $mrp, $price, $barcode): Listing {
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

            ProductImage::query()->create([
                'product_id' => $product->id,
                'sort_order' => 1,
                'path' => 'products/grocery-fresh-vegetables.png',
                'is_primary' => true,
                'status' => ProductImageStatus::Live,
            ]);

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
}
