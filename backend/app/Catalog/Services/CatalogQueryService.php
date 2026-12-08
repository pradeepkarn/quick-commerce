<?php

namespace App\Catalog\Services;

use App\Catalog\Contracts\HomeBannerSourceInterface;
use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Category;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\Product;
use App\Models\ProductImage;
use App\Search\Contracts\ProductSearchInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;

class CatalogQueryService
{
    public function __construct(
        private readonly ProductSearchInterface $search,
        private readonly HomeBannerSourceInterface $banners,
    ) {}

    /** @return list<array<string, mixed>> */
    public function categoryTree(string $storeId): array
    {
        $categories = Category::query()->where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')->orderBy('id')->get()->groupBy('parent_id');
        $available = $this->catalog($storeId)->join('verticals as store_vertical', 'products.vertical_id', '=', 'store_vertical.id')
            ->toBase()->select('store_vertical.category_id')->distinct()->pluck('store_vertical.category_id')->flip();

        $branch = function (int|string $parentId) use (&$branch, $categories, $available): array {
            return collect($categories->get($parentId, []))->map(fn (Category $category) => [
                'id' => (string) $category->id,
                'name' => $category->name,
                'image' => $this->image(null, null, $category->name),
                'children' => $branch($category->id),
            ])->filter(fn (array $category) => $available->has((int) $category['id']) || $category['children'] !== [])->values()->all();
        };

        return array_values($branch(''));
    }

    /**
     * @param  array<string, mixed>  $queryParams
     * @return array<string, mixed>
     */
    public function categoryProducts(string $storeId, string $id, array $queryParams): array
    {
        $categories = Category::query()->get()->keyBy('id');
        $category = ctype_digit($id) ? $categories->get((int) $id) : null;
        $visited = [];
        for ($ancestor = $category; $ancestor !== null; $ancestor = $categories->get($ancestor->parent_id)) {
            if (isset($visited[$ancestor->id]) || ! $ancestor->is_active || ($ancestor->parent_id !== null && ! $categories->has($ancestor->parent_id))) {
                $category = null;
                break;
            }
            $visited[$ancestor->id] = true;
        }
        if ($category === null) {
            $this->abortNotFound('Category not found.');
        }

        $children = $categories->filter(fn (Category $child) => $child->is_active)->groupBy('parent_id');
        $subCategoryId = isset($queryParams['subCategoryId']) ? (int) $queryParams['subCategoryId'] : 0;
        if ($subCategoryId > 0 && ! $children->get($category->id, collect())->contains('id', $subCategoryId)) {
            $this->abortInvalid(['subCategoryId' => ['Select an active subcategory of this category.']]);
        }

        $ids = [$subCategoryId ?: $category->id];
        for ($index = 0; $index < count($ids); $index++) {
            foreach ($children->get($ids[$index], []) as $child) {
                $ids[] = $child->id;
            }
        }

        $query = $this->catalog($storeId)->whereHas('vertical', fn (Builder $vertical) => $vertical->whereIn('category_id', $ids));

        return $this->productPage(
            $query,
            $storeId,
            (string) ($queryParams['sort'] ?? 'relevance'),
            is_string($queryParams['cursor'] ?? null) ? $queryParams['cursor'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $queryParams
     * @return array<string, mixed>
     */
    public function searchProducts(string $storeId, array $queryParams): array
    {
        $ids = array_values($this->search->search(trim((string) $queryParams['q']), $this->catalogIds($storeId))->productIds);
        $sort = (string) ($queryParams['sort'] ?? 'relevance');
        $encoded = is_string($queryParams['cursor'] ?? null) ? $queryParams['cursor'] : null;
        if ($sort !== 'relevance') {
            return $this->productPage($this->catalog($storeId)->whereIntegerInRaw('products.id', $ids), $storeId, $sort, $encoded);
        }

        $cursor = $this->storeCursor($encoded, $storeId);
        $after = $cursor?->toArray()['after'] ?? null;
        $position = is_int($after) ? array_search($after, $ids, true) : false;
        if ($cursor && $position === false) {
            $this->abortInvalid(['cursor' => ['Invalid pagination cursor.']]);
        }
        $page = array_slice($ids, $position === false ? 0 : $position + 1, 25);
        $pageIds = array_slice($page, 0, 24);

        return [
            'data' => $this->rankedProducts($storeId, $pageIds)->map(fn (Product $product) => $this->card($product))->values()->all(),
            'nextCursor' => count($page) > 24 ? (new Cursor(['after' => $pageIds[23], 'store_cursor' => $storeId]))->encode() : null,
        ];
    }

    /** @return array{terms: list<string>, products: list<array<string, mixed>>} */
    public function suggestions(string $storeId, string $rawTerm): array
    {
        $term = trim($rawTerm);
        $ids = $term === '' ? [] : array_values($this->search->search($term, $this->catalogIds($storeId))->productIds);
        $products = $this->rankedProducts($storeId, array_slice($ids, 0, 6));

        return [
            'terms' => array_values($products->pluck('title')->unique()->map(fn ($t): string => (string) $t)->all()),
            'products' => array_values($products->take(4)->map(fn (Product $product) => $this->card($product))->all()),
        ];
    }

    /** @return array{sections: list<array<string, mixed>>} */
    public function home(string $storeId): array
    {
        $sections = [];
        $categories = $this->categoryTree($storeId);
        $bannerItems = $this->homeBanners($storeId, $categories);
        if ($bannerItems !== []) {
            $sections[] = ['type' => 'banners', 'id' => 'banners', 'items' => $bannerItems];
        }
        if ($categories !== []) {
            $sections[] = ['type' => 'categoryGrid', 'id' => 'categories', 'title' => 'Shop by category', 'categories' => $categories];
        }
        $products = $this->catalog($storeId)->orderByDesc('products.id')->limit(12)->get();
        if ($products->isNotEmpty()) {
            $sections[] = [
                'type' => 'productRail',
                'id' => 'new-arrivals',
                'title' => 'New arrivals',
                'seeAll' => ['type' => 'collection', 'collectionId' => 'new-arrivals'],
                'products' => $products->map(fn (Product $product) => $this->card($product))->values()->all(),
            ];
        }

        foreach ($categories as $topCategory) {
            $descendantIds = $this->collectCategoryIds($topCategory);
            $railProducts = $this->catalog($storeId)
                ->whereHas('vertical', fn (Builder $vertical) => $vertical->whereIn('category_id', $descendantIds))
                ->orderByDesc('products.id')
                ->limit(10)
                ->get();

            if ($railProducts->isNotEmpty()) {
                $sections[] = [
                    'type' => 'productRail',
                    'id' => 'cat-'.$topCategory['id'],
                    'title' => $topCategory['name'],
                    'seeAll' => ['type' => 'category', 'categoryId' => $topCategory['id']],
                    'products' => $railProducts->map(fn (Product $product) => $this->card($product))->values()->all(),
                ];
            }
        }

        return ['sections' => $sections];
    }

    /**
     * Live home banners whose link works for this store, in the app's Link shape. A banner pointing at a
     * category or product the store doesn't show is skipped rather than sent as a dead link.
     *
     * @param  list<array<string, mixed>>  $categoryTree
     * @return list<array{image: array<string, mixed>, link: array<string, string>}>
     */
    private function homeBanners(string $storeId, array $categoryTree): array
    {
        $live = $this->banners->liveBanners();
        if ($live === []) {
            return [];
        }

        $paths = [];
        $walk = function (array $nodes, array $parents) use (&$walk, &$paths): void {
            foreach ($nodes as $node) {
                $path = [...$parents, (string) $node['id']];
                $paths[(string) $node['id']] = $path;
                $walk($node['children'] ?? [], $path);
            }
        };
        $walk($categoryTree, []);

        $productIds = array_values(array_map(fn (array $b) => (int) $b['linkValue'], array_filter($live, fn (array $b) => $b['linkType'] === 'product')));
        $visibleProducts = $productIds === [] ? [] : array_flip(array_map('strval', $this->catalog($storeId)->toBase()
            ->whereIn('products.id', $productIds)->pluck('products.id')->all()));

        $items = [];
        foreach ($live as $banner) {
            $value = $banner['linkValue'];
            $link = match ($banner['linkType']) {
                'category' => isset($paths[$value])
                    ? array_filter(['type' => 'category', 'categoryId' => $paths[$value][0], 'subCategoryId' => $paths[$value][1] ?? null], fn ($v) => $v !== null)
                    : null,
                'product' => isset($visibleProducts[$value]) ? ['type' => 'product', 'productId' => $value] : null,
                'search' => ['type' => 'search', 'query' => $value],
                'collection' => ['type' => 'collection', 'collectionId' => $value],
                'url' => ['type' => 'url', 'url' => $value],
                default => null,
            };
            if ($link === null) {
                continue;
            }
            $items[] = ['image' => $banner['image'], 'link' => $link];
            if (count($items) >= HomeBannerSourceInterface::MAX_ON_HOME) {
                break;
            }
        }

        return $items;
    }

    /** @return array<string, mixed> */
    public function collection(string $storeId, string $id, ?string $encodedCursor): array
    {
        if ($id !== 'new-arrivals') {
            $this->abortNotFound('Collection not found.');
        }

        return $this->productPage(
            $this->catalog($storeId),
            $storeId,
            'newest',
            $encodedCursor,
            header: ['id' => $id, 'title' => 'New arrivals', 'banner' => null],
        );
    }

    /** @return array<string, mixed> */
    public function product(string $storeId, string $id): array
    {
        $product = ctype_digit($id)
            ? $this->catalog($storeId)->with(['brand', 'vertical', 'storeListing.sellerProfile'])->find((int) $id)
            : null;

        if ($product === null) {
            $this->abortNotFound('Product not found.');
        }

        $categoryId = $product->vertical->category_id;
        $categories = Category::query()->get()->keyBy('id');
        $visited = [];
        for ($category = $categories->get($categoryId); $category !== null; $category = $categories->get($category->parent_id)) {
            if (isset($visited[$category->id]) || ! $category->is_active || ($category->parent_id !== null && ! $categories->has($category->parent_id))) {
                $this->abortNotFound('Product not found.');
            }
            $visited[$category->id] = true;
        }

        /** @var Listing $buyBox */
        $buyBox = $product->storeListing;
        $offers = $this->publishedOffers(Listing::query(), $storeId)
            ->whereHas('variant', fn (Builder $variant) => $variant->where('product_id', $product->id)->where('qc_status', VariantQcStatus::Approved))
            ->with('variant')->orderByRaw('case when stock > 0 then 0 else 1 end')
            ->orderBy('selling_price')->orderBy('id')->get();
        $variants = $offers->prepend($buyBox)->unique('product_variant_id')
            ->map(fn (Listing $offer) => $this->variant($product, $offer))->values()->all();
        $storePhotos = $buyBox->photos
            ->map(fn (ListingPhoto $photo) => $this->image($photo->url(), $photo->url(320), $product->title))
            ->values()
            ->all();
        $catalogPhotos = $product->images->sortByDesc('is_primary')
            ->map(fn (ProductImage $photo) => $this->image($photo->url(), $photo->url(320), $product->title))->values()->all();
        $photos = [...$storePhotos, ...$catalogPhotos];
        $declaration = $product->sellerDeclarations()->where('seller_profile_id', $buyBox->seller_profile_id)->first();
        $details = collect($product->specs ?? [])
            ->mapWithKeys(fn ($value, $key) => [str((string) $key)->replace('_', ' ')->headline()->toString() => $value])
            ->merge([
                'Country of origin' => $declaration?->country_of_origin,
                'Manufacturer' => $declaration?->manufacturer_name,
                'FSSAI licence' => $declaration?->fssai_licence,
            ])->filter(fn ($value) => is_scalar($value) && $value !== '')
            ->map(fn ($value, $label) => ['label' => $label, 'value' => is_bool($value) ? ($value ? 'Yes' : 'No') : (string) $value])->values()->all();
        $similar = $this->catalog($storeId)->whereKeyNot($product->id)
            ->whereHas('vertical', fn (Builder $vertical) => $vertical->where('category_id', $categoryId))
            ->orderByDesc('products.id')->limit(8)->get()->map(fn (Product $item) => $this->card($item))->values()->all();

        return [
            'id' => (string) $product->id,
            'name' => $product->title,
            'brand' => $product->brand?->name,
            'images' => $photos === [] ? [$this->image(null, null, $product->title)] : $photos,
            'variants' => $variants,
            'details' => $details,
            'description' => $product->description,
            'storeNote' => $buyBox->note,
            'isVeg' => $product->food_mark?->isVeg(),
            'seller' => ['id' => (string) $buyBox->seller_profile_id, 'name' => $buyBox->sellerProfile->store_name],
            'categoryId' => (string) $categoryId,
            'similar' => $similar,
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return list<int>
     */
    private function collectCategoryIds(array $node): array
    {
        $ids = [(int) $node['id']];
        foreach ($node['children'] ?? [] as $child) {
            array_push($ids, ...$this->collectCategoryIds($child));
        }

        return $ids;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Product>
     */
    private function rankedProducts(string $storeId, array $ids): Collection
    {
        $products = $this->catalog($storeId)->whereIntegerInRaw('products.id', $ids)->get()->keyBy('id');

        return collect($ids)->map(fn (int $id) => $products->get($id))->filter()->values();
    }

    private function storeCursor(?string $encoded, string $storeId): ?Cursor
    {
        $cursor = $encoded !== null && strlen($encoded) <= 512 ? Cursor::fromEncoded($encoded) : null;
        if ($encoded !== null && (! $cursor || ($cursor->toArray()['store_cursor'] ?? null) !== $storeId)) {
            $this->abortInvalid(['cursor' => ['Invalid pagination cursor.']]);
        }

        return $cursor;
    }

    /**
     * @param  Builder<Product>  $query
     * @param  array<string, mixed>|null  $header
     * @return array<string, mixed>
     */
    private function productPage(Builder $query, string $storeId, string $sort, ?string $encoded, ?array $header = null): array
    {
        $effectiveSort = $header === null ? $sort : 'newest';
        $sortColumn = match ($effectiveSort) {
            'price_asc', 'price_desc' => 'store_price',
            'discount' => 'store_discount',
            default => 'products.id',
        };
        $cursor = $this->storeCursor($encoded, $storeId);
        if ($cursor && (! is_numeric($cursor->toArray()[$sortColumn] ?? null) || ! is_numeric($cursor->toArray()['products.id'] ?? null))) {
            $this->abortInvalid(['cursor' => ['Invalid pagination cursor.']]);
        }

        if ($sortColumn !== 'products.id') {
            $query->orderBy($sortColumn, $effectiveSort === 'price_asc' ? 'asc' : 'desc');
        }
        $page = $query->orderByDesc('products.id')->cursorPaginate(24, ['*'], 'cursor', $cursor);
        $next = $page->nextCursor();

        return [
            'data' => $page->getCollection()->map(fn (Product $product) => $this->card($product))->values()->all(),
            'nextCursor' => $next ? (new Cursor([$sortColumn => $next->parameter($sortColumn), 'products.id' => $next->parameter('products.id'), 'store_cursor' => $storeId]))->encode() : null,
            ...($header === null ? [] : ['header' => $header]),
        ];
    }

    /** @return Builder<Product> */
    private function catalog(string $storeId): Builder
    {
        $winner = $this->publishedOffers(Listing::query(), $storeId)
            ->select('listings.id')
            ->whereHas('variant', fn ($variant) => $variant->whereColumn('product_variants.product_id', 'products.id'))
            ->orderByRaw('case when listings.stock > 0 then 0 else 1 end')->orderBy('listings.selling_price')->orderBy('listings.id')->limit(1);

        return Product::query()->select('products.*', 'store_offer.id as store_listing_id', 'store_offer.selling_price as store_price')
            ->selectRaw('case when store_offer.mrp > 0 then round(100.0 * (store_offer.mrp - store_offer.selling_price) / store_offer.mrp) else 0 end as store_discount')
            ->join('listings as store_offer', fn ($join) => $join->where('store_offer.id', '=', $winner))
            ->where('products.qc_status', ProductQcStatus::Approved)
            ->whereHas('vertical', fn (Builder $vertical) => $vertical->where('is_active', true)
                ->whereHas('category', fn (Builder $category) => $category->where('is_active', true)))
            ->with(['storeListing.variant', 'storeListing.photos', 'images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove])])
            ->withCount(['variants' => fn (Builder $variant) => $variant->where('qc_status', VariantQcStatus::Approved)
                ->whereExists($this->publishedOffers(Listing::query(), $storeId)->select('listings.id')
                    ->whereColumn('listings.product_variant_id', 'product_variants.id')->toBase())]);
    }

    /** @return list<int> */
    private function catalogIds(string $storeId): array
    {
        return array_values($this->catalog($storeId)->toBase()->select('products.id')->pluck('products.id')->map(fn ($id) => (int) $id)->all());
    }

    /**
     * @param  Builder<Listing>  $query
     * @return Builder<Listing>
     */
    private function publishedOffers(Builder $query, string $storeId): Builder
    {
        return $query->where('store_id', $storeId)->where('status', ListingStatus::Active)->declarationsMet()
            ->whereHas('variant', fn ($variant) => $variant->where('qc_status', VariantQcStatus::Approved))
            ->whereHas('sellerProfile', fn (Builder $seller) => $seller->where('status', SellerStatus::Approved));
    }

    /** @return array<string, mixed> */
    private function card(Product $product): array
    {
        /** @var Listing $listing */
        $listing = $product->storeListing;
        /** @var ProductImage|null $photo */
        $photo = $product->images->firstWhere('is_primary', true) ?? $product->images->first();

        return [
            'id' => (string) $product->id,
            'name' => $product->title,
            'image' => $this->image($photo?->url(), $photo?->url(320), $product->title),
            'defaultVariant' => $this->variant($product, $listing),
            'variantCount' => (int) $product->variants_count,
            'badge' => null,
            'isVeg' => $product->food_mark?->isVeg(),
        ];
    }

    /** @return array<string, mixed> */
    private function variant(Product $product, Listing $listing): array
    {
        $variant = $listing->variant;
        $quantity = $variant->net_quantity ?? $product->net_quantity;
        $unit = ($variant->net_quantity_unit ?? $product->net_quantity_unit)?->value;
        $supportedUnit = in_array($unit, ['g', 'kg', 'ml', 'l', 'pack'], true);

        return [
            'id' => (string) $variant->id,
            'label' => NetQuantityUnit::shopperLabel($quantity, $variant->net_quantity_unit ?? $product->net_quantity_unit) ?? '1 piece',
            'netQuantity' => $supportedUnit || $unit === 'count' ? (float) ($quantity ?? 1) : 1,
            'unit' => $supportedUnit ? $unit : 'pc',
            'mrp' => $listing->mrp,
            'price' => $listing->selling_price,
            'discountPercent' => $listing->mrp > 0 ? max(0, (int) round(100 * (1 - $listing->selling_price / $listing->mrp))) : 0,
            'inStock' => $listing->stock > 0,
            'maxQty' => $listing->maxPerOrder(),
            'lowStockQty' => $listing->stock > 0 && $listing->stock <= 3 ? $listing->stock : null,
        ];
    }

    /** @return array{url: string, thumbUrl: string, alt: string} */
    private function image(?string $url, ?string $thumbUrl, string $alt): array
    {
        $url ??= asset('catalog-placeholder.png');

        return ['url' => $url, 'thumbUrl' => $thumbUrl ?? $url, 'alt' => $alt];
    }

    private function abortNotFound(string $message): never
    {
        throw new HttpResponseException(response()->json([
            'error' => ['code' => 'not_found', 'message' => $message],
        ], 404));
    }

    /** @param array<string, list<string>> $fields */
    private function abortInvalid(array $fields): never
    {
        throw new HttpResponseException(response()->json([
            'error' => [
                'code' => 'validation_failed',
                'message' => 'Please check the highlighted fields.',
                'fields' => $fields,
            ],
        ], 422));
    }
}
