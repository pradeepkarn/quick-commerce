<?php

namespace App\Insights;

use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Insights\Models\InsightEvent;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Picks products for the recommendation rows (docs/prompts/visitor-insights.md, T3). Every product it returns is
 * approved, has a live buy-box listing and is in stock, loaded with what a product card needs.
 */
class Recommender
{
    public const ROW = 8;

    public const MIN_POPULAR = 4;

    private const POPULAR_DAYS = 14;

    private const ALSO_VIEWED_DAYS = 90;

    /**
     * Products they looked at recently and have not ordered, latest first.
     *
     * @return Collection<int, Product>
     */
    public function recentlyViewed(InterestProfile $profile, int $limit = self::ROW): Collection
    {
        $ids = array_slice(array_values(array_diff($profile->viewed, $profile->ordered)), 0, $limit * 2);

        return $this->inOrder($ids, $limit);
    }

    /**
     * New-to-them products in the types they like, close to their price band and brands, popular first.
     *
     * @param  list<int>  $exclude
     * @return Collection<int, Product>
     */
    public function pickedForYou(InterestProfile $profile, array $exclude = [], int $limit = self::ROW): Collection
    {
        if ($profile->verticals === []) {
            return new Collection;
        }

        $topVerticals = array_slice($profile->verticals, 0, 5, true);
        $maxVertical = $topVerticals === [] ? 1.0 : (max($topVerticals) ?: 1.0);
        $maxBrand = $profile->brands === [] ? 1.0 : (max($profile->brands) ?: 1.0);
        $skip = array_values(array_unique([...$exclude, ...$profile->ordered, ...array_slice($profile->viewed, 0, 12)]));

        $candidates = $this->buyable()
            ->whereIn('vertical_id', array_keys($topVerticals))
            ->when($skip !== [], fn (Builder $q) => $q->whereNotIn('id', $skip))
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'vertical_id', 'brand_id', 'min_price']);

        if ($candidates->isEmpty()) {
            return new Collection;
        }

        $popularity = $this->popularity($candidates->modelKeys());
        $maxPopular = max(1, max($popularity ?: [0]));

        $scores = [];
        foreach ($candidates as $product) {
            $score = ($topVerticals[$product->vertical_id] ?? 0) / $maxVertical * 3
                + ($profile->brands[$product->brand_id] ?? 0) / $maxBrand
                + $this->priceCloseness($product->min_price, $profile->priceLow, $profile->priceHigh) * 1.5
                + log(1 + ($popularity[$product->id] ?? 0)) / log(1 + $maxPopular);
            $scores[$product->id] = $score;
        }
        arsort($scores);

        return $this->inOrder(array_slice(array_keys($scores), 0, $limit), $limit);
    }

    /**
     * Most viewed and carted by everyone in the last two weeks. With $fillWithNewest, the newest products make up a
     * short row; otherwise a row with fewer than MIN_POPULAR products comes back empty (too little data to call it
     * popular).
     *
     * @param  list<int>  $exclude
     * @return Collection<int, Product>
     */
    public function popular(array $exclude = [], int $limit = self::ROW, bool $fillWithNewest = false): Collection
    {
        /** @var list<int> $ranked */
        $ranked = Cache::remember('insights.popular', 1800, function () {
            $since = now()->subDays(self::POPULAR_DAYS);
            $views = InsightEvent::query()->toBase()
                ->where('type', 'product_view')->where('subject_type', 'product')->where('created_at', '>=', $since)
                ->selectRaw('subject_id, count(distinct visitor_id) as score')->groupBy('subject_id')
                ->pluck('score', 'subject_id');
            $carts = InsightEvent::query()->toBase()
                ->where('type', 'add_to_cart')->where('created_at', '>=', $since)->whereNotNull('meta')
                ->selectRaw("json_extract(meta, '$.product_id') as product_id, count(distinct visitor_id) as score")
                ->groupBy('product_id')->pluck('score', 'product_id');

            $scores = [];
            foreach ($views as $id => $n) {
                $scores[(int) $id] = (int) $n;
            }
            foreach ($carts as $id => $n) {
                $scores[(int) $id] = ($scores[(int) $id] ?? 0) + 3 * (int) $n;
            }
            unset($scores[0]);
            arsort($scores);

            return array_slice(array_keys($scores), 0, 100);
        });

        $ids = array_values(array_diff($ranked, $exclude));
        $products = $this->inOrder($ids, $limit);

        if (! $fillWithNewest) {
            return $products->count() >= self::MIN_POPULAR ? $products : new Collection;
        }

        if ($products->count() < $limit) {
            $fill = $this->buyable()->whereNotIn('id', [...$exclude, ...$products->modelKeys()])
                ->orderByDesc('id')->limit($limit - $products->count())->get();
            $products = $products->concat($fill);
        }

        return $products;
    }

    /**
     * Products viewed by the same visitors who viewed these ones; then the same type at a similar price.
     *
     * @param  list<int>  $productIds
     * @param  list<int>  $exclude
     * @return Collection<int, Product>
     */
    public function alsoViewed(array $productIds, array $exclude = [], int $limit = self::ROW): Collection
    {
        $productIds = array_values(array_unique(array_filter($productIds)));
        if ($productIds === []) {
            return new Collection;
        }
        $exclude = array_values(array_unique([...$exclude, ...$productIds]));
        sort($productIds);

        /** @var list<int> $ranked */
        $ranked = Cache::remember('insights.also-viewed.'.md5(implode(',', $productIds)), 21600, function () use ($productIds) {
            $since = now()->subDays(self::ALSO_VIEWED_DAYS);

            return DB::table('insight_events as seen')
                ->join('insight_events as other', 'other.visitor_id', '=', 'seen.visitor_id')
                ->where('seen.type', 'product_view')->where('seen.subject_type', 'product')->whereIn('seen.subject_id', $productIds)
                ->where('seen.created_at', '>=', $since)
                ->where('other.type', 'product_view')->where('other.subject_type', 'product')->whereNotIn('other.subject_id', $productIds)
                ->where('other.created_at', '>=', $since)
                ->selectRaw('other.subject_id as product_id, count(distinct other.visitor_id) as visitors')
                ->groupBy('other.subject_id')
                ->orderByDesc('visitors')
                ->limit(50)
                ->pluck('product_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        });

        $products = $this->inOrder(array_values(array_diff($ranked, $exclude)), $limit);
        if ($products->count() >= $limit) {
            return $products;
        }

        // Not enough shared views yet: the same type at a similar price
        $base = Product::query()->whereIn('id', $productIds)->get(['id', 'vertical_id', 'min_price']);
        $price = (int) $base->avg('min_price');
        $fill = $this->buyable()
            ->whereIn('vertical_id', $base->pluck('vertical_id')->unique()->all())
            ->whereNotIn('id', [...$exclude, ...$products->modelKeys()])
            // min_price is unsigned on MariaDB, so the gap is worked out without going below zero
            ->when($price > 0, fn (Builder $q) => $q->orderByRaw('case when min_price >= ? then min_price - ? else ? - min_price end', [$price, $price, $price]))
            ->orderByDesc('id')
            ->limit($limit - $products->count())
            ->get();

        return $products->concat($fill);
    }

    /**
     * Products the storefront sells right now, with what a product card shows.
     *
     * @return Builder<Product>
     */
    public function buyable(): Builder
    {
        return Product::query()
            ->where('products.qc_status', ProductQcStatus::Approved)
            ->whereNotNull('products.buy_box_listing_id')
            ->where('products.in_stock', true)
            ->with([
                'brand',
                'images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderBy('sort_order'),
                'buyBoxListing.sellerProfile',
                'buyBoxListing.variant',
            ]);
    }

    /**
     * Buyable products with these ids, in the order given.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Product>
     */
    private function inOrder(array $ids, int $limit): Collection
    {
        if ($ids === []) {
            return new Collection;
        }
        $rank = array_flip($ids);

        return $this->buyable()->whereIn('id', $ids)->get()
            ->sortBy(fn (Product $p) => $rank[$p->id])
            ->take($limit)
            ->values();
    }

    /**
     * Visitors who viewed each product in the last two weeks.
     *
     * @param  array<int, int|string>  $ids
     * @return array<int, int>
     */
    private function popularity(array $ids): array
    {
        return InsightEvent::query()->toBase()
            ->where('type', 'product_view')->where('subject_type', 'product')->whereIn('subject_id', $ids)
            ->where('created_at', '>=', now()->subDays(self::POPULAR_DAYS))
            ->selectRaw('subject_id, count(distinct visitor_id) as visitors')->groupBy('subject_id')
            ->pluck('visitors', 'subject_id')
            ->mapWithKeys(fn ($n, $id) => [(int) $id => (int) $n])
            ->all();
    }

    /**
     * 1 inside their price band, falling towards 0 the further outside it.
     */
    private function priceCloseness(?int $price, ?int $low, ?int $high): float
    {
        if ($price === null || $low === null || $high === null) {
            return 0.5;
        }
        if ($price >= $low && $price <= $high) {
            return 1.0;
        }
        $edge = $price < $low ? $low : $high;

        return max(0.0, 1 - abs($price - $edge) / max(1, $edge));
    }
}
