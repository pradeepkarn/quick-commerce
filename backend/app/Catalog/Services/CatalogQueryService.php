<?php

namespace App\Catalog\Services;

use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Search\Contracts\ProductSearchInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;

class CatalogQueryService
{
    public function __construct(
        private readonly ProductSearchInterface $search,
    ) {}

    public function requireStore(Request $request): void
    {
        if (! filled($request->header('X-Store-Id'))) {
            $this->abortInvalid(['X-Store-Id' => ['Select a delivery store.']]);
        }
    }

    /** @return list<array<string, mixed>> */
    public function categoryTree(): array
    {
        $categories = Category::query()->where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')->orderBy('id')->get()->groupBy('parent_id');

        $branch = function (int|string $parentId) use (&$branch, $categories): array {
            return array_values(collect($categories->get($parentId, []))->map(fn (Category $category) => [
                'id' => (string) $category->id,
                'name' => $category->name,
                'image' => $this->image(null, null, $category->name),
                'children' => $branch($category->id),
            ])->all());
        };

        return $branch('');
    }

    /**
     * @param  array<string, mixed>  $queryParams
     * @return array<string, mixed>
     */
    public function categoryProducts(string $id, array $queryParams): array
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

        $query = $this->catalog()->whereHas('vertical', fn (Builder $vertical) => $vertical->whereIn('category_id', $ids));

        return $this->productPage(
            $query,
            (string) ($queryParams['sort'] ?? 'relevance'),
            is_string($queryParams['cursor'] ?? null) ? $queryParams['cursor'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $queryParams
     * @return array<string, mixed>
     */
    public function searchProducts(array $queryParams): array
    {
        $ids = array_values($this->search->search(trim((string) $queryParams['q']))->productIds);
        $query = $this->catalog()->whereIntegerInRaw('products.id', $ids);
        $sort = (string) ($queryParams['sort'] ?? 'relevance');
        $ranked = $ids !== [] && $sort === 'relevance';
        if ($ranked) {
            $query->selectRaw($this->searchRank($ids).' as search_rank');
        }

        return $this->productPage(
            $query,
            $sort,
            is_string($queryParams['cursor'] ?? null) ? $queryParams['cursor'] : null,
            ranked: $ranked,
        );
    }

    /** @return array{terms: list<string>, products: list<array<string, mixed>>} */
    public function suggestions(string $rawTerm): array
    {
        $term = trim($rawTerm);
        $ids = $term === '' ? [] : array_values($this->search->search($term)->productIds);
        $products = $ids === []
            ? collect()
            : $this->catalog()->whereIntegerInRaw('products.id', $ids)->orderByRaw($this->searchRank($ids))->limit(6)->get();

        return [
            'terms' => array_values($products->pluck('title')->unique()->map(fn ($t): string => (string) $t)->all()),
            'products' => array_values($products->take(4)->map(fn (Product $product) => $this->card($product))->all()),
        ];
    }

    /** @return array{sections: list<array<string, mixed>>} */
    public function home(): array
    {
        $sections = [];
        $categories = $this->categoryTree();
        if ($categories !== []) {
            $sections[] = ['type' => 'categoryGrid', 'id' => 'categories', 'title' => 'Shop by category', 'categories' => $categories];
        }
        $products = $this->catalog()->orderByDesc('id')->limit(12)->get();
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
            $railProducts = $this->catalog()
                ->whereHas('vertical', fn (Builder $vertical) => $vertical->whereIn('category_id', $descendantIds))
                ->orderByDesc('id')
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

    /** @return array<string, mixed> */
    public function collection(string $id, ?string $encodedCursor): array
    {
        if ($id !== 'new-arrivals') {
            $this->abortNotFound('Collection not found.');
        }

        return $this->productPage(
            $this->catalog(),
            'newest',
            $encodedCursor,
            header: ['id' => $id, 'title' => 'New arrivals', 'banner' => null],
        );
    }

    /** @return array<string, mixed> */
    public function product(string $id): array
    {
        $product = ctype_digit($id)
            ? $this->catalog()->with(['brand', 'vertical', 'buyBoxListing.sellerProfile'])->find((int) $id)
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
        $buyBox = $product->buyBoxListing;
        $offers = $this->publishedOffers(Listing::query())
            ->where('seller_profile_id', $buyBox->seller_profile_id)
            ->whereHas('variant', fn (Builder $variant) => $variant->where('product_id', $product->id)->where('qc_status', VariantQcStatus::Approved))
            ->with('variant')->orderByRaw('case when stock > 0 then 0 else 1 end')
            ->orderBy('selling_price')->orderBy('id')->get();
        $variants = $offers->prepend($buyBox)->unique('product_variant_id')
            ->map(fn (Listing $offer) => $this->variant($product, $offer))->values()->all();
        $photos = $product->images->sortByDesc('is_primary')
            ->map(fn (ProductImage $photo) => $this->image($photo->url(), $photo->url(320), $product->title))->values()->all();
        $declaration = $product->sellerDeclarations()->where('seller_profile_id', $buyBox->seller_profile_id)->first();
        $details = collect($product->specs ?? [])
            ->mapWithKeys(fn ($value, $key) => [str((string) $key)->replace('_', ' ')->headline()->toString() => $value])
            ->merge([
                'Country of origin' => $declaration?->country_of_origin,
                'Manufacturer' => $declaration?->manufacturer_name,
                'FSSAI licence' => $declaration?->fssai_licence,
            ])->filter(fn ($value) => is_scalar($value) && $value !== '')
            ->map(fn ($value, $label) => ['label' => $label, 'value' => is_bool($value) ? ($value ? 'Yes' : 'No') : (string) $value])->values()->all();
        $similar = $this->catalog()->whereKeyNot($product->id)
            ->whereHas('vertical', fn (Builder $vertical) => $vertical->where('category_id', $categoryId))
            ->orderByDesc('id')->limit(8)->get()->map(fn (Product $item) => $this->card($item))->values()->all();

        return [
            'id' => (string) $product->id,
            'name' => $product->title,
            'brand' => $product->brand?->name,
            'images' => $photos === [] ? [$this->image(null, null, $product->title)] : $photos,
            'variants' => $variants,
            'details' => $details,
            'description' => $product->description,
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

    /** @param list<int> $ids */
    private function searchRank(array $ids): string
    {
        $cases = [];
        foreach ($ids as $rank => $id) {
            $cases[] = 'when '.(int) $id.' then '.(int) $rank;
        }

        return '(case products.id '.implode(' ', $cases).' else '.count($ids).' end)';
    }

    /**
     * @param  Builder<Product>  $query
     * @param  array<string, mixed>|null  $header
     * @return array<string, mixed>
     */
    private function productPage(Builder $query, string $sort, ?string $encoded, bool $ranked = false, ?array $header = null): array
    {
        $effectiveSort = $header === null ? $sort : 'newest';
        $sortColumn = match ($effectiveSort) {
            'price_asc', 'price_desc' => 'min_price',
            'discount' => 'discount_percent',
            default => $ranked ? 'search_rank' : 'id',
        };
        $cursor = is_string($encoded) && strlen($encoded) <= 512 ? Cursor::fromEncoded($encoded) : null;
        if ($encoded !== null && (! $cursor || ! is_numeric($cursor->toArray()[$sortColumn] ?? null) || ! is_numeric($cursor->toArray()['id'] ?? null))) {
            $this->abortInvalid(['cursor' => ['Invalid pagination cursor.']]);
        }

        if ($ranked) {
            $query->orderBy('search_rank');
        } elseif ($sortColumn !== 'id') {
            $query->whereNotNull($sortColumn)->orderBy($sortColumn, $effectiveSort === 'price_asc' ? 'asc' : 'desc');
        }
        $page = $query->orderByDesc('id')->cursorPaginate(24, ['*'], 'cursor', $cursor);

        return [
            'data' => $page->getCollection()->map(fn (Product $product) => $this->card($product))->values()->all(),
            'nextCursor' => $page->nextCursor()?->encode(),
            ...($header === null ? [] : ['header' => $header]),
        ];
    }

    /** @return Builder<Product> */
    private function catalog(): Builder
    {
        return Product::query()->where('qc_status', ProductQcStatus::Approved)
            ->whereHas('vertical', fn (Builder $vertical) => $vertical->where('is_active', true)
                ->whereHas('category', fn (Builder $category) => $category->where('is_active', true)))
            ->whereHas('buyBoxListing', fn (Builder $listing) => $listing->where('status', ListingStatus::Active)->declarationsMet()
                ->whereHas('sellerProfile', fn (Builder $seller) => $seller->where('status', SellerStatus::Approved))
                ->whereHas('variant', fn (Builder $variant) => $variant->where('qc_status', VariantQcStatus::Approved)))
            ->with(['buyBoxListing.variant', 'images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove])])
            ->withCount(['variants' => fn (Builder $variant) => $variant->where('qc_status', VariantQcStatus::Approved)
                ->whereHas('listings', fn (Builder $listing) => $listing->where('status', ListingStatus::Active)->declarationsMet()
                    ->whereHas('sellerProfile', fn (Builder $seller) => $seller->where('status', SellerStatus::Approved))
                    ->where('seller_profile_id', Listing::query()->select('seller_profile_id')->whereColumn('listings.id', 'products.buy_box_listing_id')))]);
    }

    /**
     * @param  Builder<Listing>  $query
     * @return Builder<Listing>
     */
    private function publishedOffers(Builder $query): Builder
    {
        return $query->where('status', ListingStatus::Active)->declarationsMet()
            ->whereHas('sellerProfile', fn (Builder $seller) => $seller->where('status', SellerStatus::Approved));
    }

    /** @return array<string, mixed> */
    private function card(Product $product): array
    {
        /** @var Listing $listing */
        $listing = $product->buyBoxListing;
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
