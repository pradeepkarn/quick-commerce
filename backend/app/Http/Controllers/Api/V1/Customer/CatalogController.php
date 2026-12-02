<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Search\Contracts\ProductSearchInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Validator;

class CatalogController
{
    public function categories(Request $request): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        return response()->json(['data' => $this->categoryTree()]);
    }

    private function categoryTree(): array
    {
        $categories = Category::query()->where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')->orderBy('id')->get()->groupBy('parent_id');
        $branch = function ($parentId) use (&$branch, $categories): array {
            return collect($categories->get($parentId, []))->map(fn (Category $category) => [
                'id' => (string) $category->id,
                'name' => $category->name,
                'image' => $this->image(null, null, $category->name),
                'children' => $branch($category->id),
            ])->values()->all();
        };

        return $branch('');
    }

    public function categoryProducts(Request $request, string $id): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $validator = Validator::make($request->query(), [
            'subCategoryId' => ['sometimes', 'required', 'integer', 'min:1'],
            'sort' => ['sometimes', 'required', 'in:relevance,price_asc,price_desc,discount,newest'],
            'cursor' => ['sometimes', 'required', 'string', 'max:512'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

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
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Category not found.']], 404);
        }

        $children = $categories->filter(fn (Category $child) => $child->is_active)->groupBy('parent_id');
        $subCategoryId = $request->integer('subCategoryId');
        if ($subCategoryId && ! $children->get($category->id, collect())->contains('id', $subCategoryId)) {
            return $this->invalid(['subCategoryId' => ['Select an active subcategory of this category.']]);
        }

        $ids = [$subCategoryId ?: $category->id];
        for ($index = 0; $index < count($ids); $index++) {
            foreach ($children->get($ids[$index], []) as $child) {
                $ids[] = $child->id;
            }
        }

        $query = $this->catalog()->whereHas('vertical', fn (Builder $vertical) => $vertical->whereIn('category_id', $ids));

        return $this->productPage($request, $query);
    }

    public function search(Request $request, ProductSearchInterface $search): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $validator = Validator::make($request->query(), [
            'q' => ['required', 'string', 'max:120'],
            'sort' => ['sometimes', 'required', 'in:relevance,price_asc,price_desc,discount,newest'],
            'cursor' => ['sometimes', 'required', 'string', 'max:512'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $ids = $search->search($request->string('q')->trim()->toString())->productIds;
        $query = $this->catalog()->whereIntegerInRaw('products.id', $ids);
        $ranked = $ids !== [] && $request->query('sort', 'relevance') === 'relevance';
        if ($ranked) {
            $query->selectRaw($this->searchRank($ids).' as search_rank');
        }

        return $this->productPage($request, $query, ranked: $ranked);
    }

    public function suggestions(Request $request, ProductSearchInterface $search): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $validator = Validator::make($request->query(), ['q' => ['nullable', 'string', 'max:120']]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $term = $request->string('q')->trim()->toString();
        $ids = $term === '' ? [] : $search->search($term)->productIds;
        $products = $ids === [] ? collect() : $this->catalog()
            ->whereIntegerInRaw('products.id', $ids)->orderByRaw($this->searchRank($ids))->limit(6)->get();

        return response()->json(['data' => [
            'terms' => $products->pluck('title')->unique()->values(),
            'products' => $products->take(4)->map(fn (Product $product) => $this->card($product))->values(),
        ]]);
    }

    public function trending(Request $request): JsonResponse
    {
        return $this->requireStore($request) ?? response()->json(['data' => ['terms' => []]]);
    }

    public function home(Request $request): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $sections = [];
        $categories = $this->categoryTree();
        if ($categories !== []) {
            $sections[] = ['type' => 'categoryGrid', 'id' => 'categories', 'title' => 'Shop by category', 'categories' => $categories];
        }
        $products = $this->catalog()->orderByDesc('id')->limit(12)->get();
        if ($products->isNotEmpty()) {
            $sections[] = [
                'type' => 'productRail', 'id' => 'new-arrivals', 'title' => 'New arrivals',
                'seeAll' => ['type' => 'collection', 'collectionId' => 'new-arrivals'],
                'products' => $products->map(fn (Product $product) => $this->card($product)),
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
                    'products' => $railProducts->map(fn (Product $product) => $this->card($product)),
                ];
            }
        }

        return response()->json(['data' => ['sections' => $sections]]);
    }

    /** @return list<int> */
    private function collectCategoryIds(array $node): array
    {
        $ids = [(int) $node['id']];
        foreach ($node['children'] ?? [] as $child) {
            array_push($ids, ...$this->collectCategoryIds($child));
        }

        return $ids;
    }

    public function collection(Request $request, string $id): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }
        if ($id !== 'new-arrivals') {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Collection not found.']], 404);
        }

        return $this->productPage($request, $this->catalog(), header: ['id' => $id, 'title' => 'New arrivals', 'banner' => null]);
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

    /** @param Builder<Product> $query */
    private function productPage(Request $request, Builder $query, bool $ranked = false, ?array $header = null): JsonResponse
    {
        $sort = $header === null ? $request->query('sort', 'relevance') : 'newest';
        $sortColumn = match ($sort) {
            'price_asc', 'price_desc' => 'min_price',
            'discount' => 'discount_percent',
            default => $ranked ? 'search_rank' : 'id',
        };
        $encoded = $request->query('cursor');
        $cursor = is_string($encoded) && strlen($encoded) <= 512 ? Cursor::fromEncoded($encoded) : null;
        if ($encoded !== null && (! $cursor || ! is_numeric($cursor->toArray()[$sortColumn] ?? null) || ! is_numeric($cursor->toArray()['id'] ?? null))) {
            return $this->invalid(['cursor' => ['Invalid pagination cursor.']]);
        }

        if ($ranked) {
            $query->orderBy('search_rank');
        } elseif ($sortColumn !== 'id') {
            $query->whereNotNull($sortColumn)->orderBy($sortColumn, $sort === 'price_asc' ? 'asc' : 'desc');
        }
        $page = $query->orderByDesc('id')->cursorPaginate(24, ['*'], 'cursor', $cursor);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Product $product) => $this->card($product))->values(),
            'nextCursor' => $page->nextCursor()?->encode(),
            ...($header === null ? [] : ['header' => $header]),
        ]);
    }

    public function product(Request $request, string $id): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $product = ctype_digit($id) ? $this->catalog()->with(['brand', 'vertical', 'buyBoxListing.sellerProfile'])->find((int) $id) : null;
        if ($product === null) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Product not found.']], 404);
        }

        $categoryId = $product->vertical->category_id;
        $categories = Category::query()->get()->keyBy('id');
        $visited = [];
        for ($category = $categories->get($categoryId); $category !== null; $category = $categories->get($category->parent_id)) {
            if (isset($visited[$category->id]) || ! $category->is_active || ($category->parent_id !== null && ! $categories->has($category->parent_id))) {
                return response()->json(['error' => ['code' => 'not_found', 'message' => 'Product not found.']], 404);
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
            ->map(fn (Listing $offer) => $this->variant($product, $offer))->values();
        $photos = $product->images->sortByDesc('is_primary')
            ->map(fn ($photo) => $this->image($photo->url(), $photo->url(320), $product->title))->values();
        $declaration = $product->sellerDeclarations()->where('seller_profile_id', $buyBox->seller_profile_id)->first();
        $details = collect($product->specs ?? [])
            ->mapWithKeys(fn ($value, $key) => [str((string) $key)->replace('_', ' ')->headline()->toString() => $value])
            ->merge([
                'Country of origin' => $declaration?->country_of_origin,
                'Manufacturer' => $declaration?->manufacturer_name,
                'FSSAI licence' => $declaration?->fssai_licence,
            ])->filter(fn ($value) => is_scalar($value) && $value !== '')
            ->map(fn ($value, $label) => ['label' => $label, 'value' => is_bool($value) ? ($value ? 'Yes' : 'No') : (string) $value])->values();
        $similar = $this->catalog()->whereKeyNot($product->id)
            ->whereHas('vertical', fn (Builder $vertical) => $vertical->where('category_id', $categoryId))
            ->orderByDesc('id')->limit(8)->get()->map(fn (Product $item) => $this->card($item));

        return response()->json(['data' => [
            'id' => (string) $product->id,
            'name' => $product->title,
            'brand' => $product->brand?->name,
            'images' => $photos->isEmpty() ? [$this->image(null, null, $product->title)] : $photos,
            'variants' => $variants,
            'details' => $details,
            'description' => $product->description,
            'isVeg' => $product->food_mark?->isVeg(),
            'seller' => ['id' => (string) $buyBox->seller_profile_id, 'name' => $buyBox->sellerProfile->store_name],
            'categoryId' => (string) $categoryId,
            'similar' => $similar,
        ]]);
    }

    /** @return Builder<Product> */
    private function catalog(): Builder
    {
        return Product::query()->where('qc_status', ProductQcStatus::Approved)
            ->whereHas('vertical', fn (Builder $vertical) => $vertical->where('is_active', true)
                ->whereHas('category', fn (Builder $category) => $category->where('is_active', true)))
            ->whereHas('buyBoxListing', fn (Builder $listing) => $this->publishedOffers($listing)
                ->whereHas('variant', fn (Builder $variant) => $variant->where('qc_status', VariantQcStatus::Approved)))
            ->with(['buyBoxListing.variant', 'images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove])])
            ->withCount(['variants' => fn (Builder $variant) => $variant->where('qc_status', VariantQcStatus::Approved)
                ->whereHas('listings', fn (Builder $listing) => $this->publishedOffers($listing)->where('seller_profile_id',
                    Listing::query()->select('seller_profile_id')->whereColumn('listings.id', 'products.buy_box_listing_id')
                ))]);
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

    private function card(Product $product): array
    {
        /** @var Listing $listing */
        $listing = $product->buyBoxListing;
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

    private function image(?string $url, ?string $thumbUrl, string $alt): array
    {
        $url ??= asset('catalog-placeholder.png');

        return ['url' => $url, 'thumbUrl' => $thumbUrl ?? $url, 'alt' => $alt];
    }

    private function requireStore(Request $request): ?JsonResponse
    {
        // The current catalog uses marketplace-wide buy boxes until store inventory is available.
        return filled($request->header('X-Store-Id')) ? null : $this->invalid(['X-Store-Id' => ['Select a delivery store.']]);
    }

    private function invalid(array $fields): JsonResponse
    {
        return response()->json(['error' => [
            'code' => 'validation_failed',
            'message' => 'Please check the highlighted fields.',
            'fields' => $fields,
        ]], 422);
    }
}
