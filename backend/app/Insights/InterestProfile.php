<?php

namespace App\Insights;

use App\Insights\Models\InsightEvent;
use App\Insights\Models\InsightVisitor;
use App\Models\Listing;
use App\Models\Product;
use App\Models\Vertical;
use Illuminate\Support\Facades\Cache;

/**
 * What one visitor (and every browser linked to the same customer) is interested in, from their last 90 days
 * (docs/prompts/visitor-insights.md, T3). Older activity counts less: a weight halves every 14 days.
 */
final class InterestProfile
{
    public const DAYS = 90;

    public const HALF_LIFE_DAYS = 14;

    private const EVENT_LIMIT = 1000;

    private const WEIGHTS = [
        'product_view' => 1.0,
        'category_view' => 1.0,
        'add_to_cart' => 3.0,
        'checkout_started' => 4.0,
        'order_placed' => 2.0,
    ];

    /**
     * @param  array<int, float>  $verticals  product type id => score, best first
     * @param  array<int, float>  $brands  brand id => score, best first
     * @param  list<int>  $viewed  product ids, most recently viewed first
     * @param  list<int>  $ordered  product ids ordered
     * @param  list<string>  $searches  latest searches first
     */
    public function __construct(
        public readonly array $verticals = [],
        public readonly array $brands = [],
        public readonly ?int $priceLow = null,
        public readonly ?int $priceHigh = null,
        public readonly array $viewed = [],
        public readonly array $ordered = [],
        public readonly array $searches = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->verticals === [] && $this->viewed === [];
    }

    /**
     * The profile for a visitor, joined with the other browsers of the same customer. Cached for ten minutes.
     */
    public static function for(?string $visitorId, ?int $userId): self
    {
        if ($visitorId === null && $userId === null) {
            return new self;
        }

        // Cached as plain data: the cache only restores allowed classes (config/cache.php serializable_classes), and an
        // object put there comes back as __PHP_Incomplete_Class on the next request
        $data = Cache::remember(
            'insights.profile.v2.'.($userId !== null ? 'u'.$userId : 'v'.$visitorId),
            600,
            fn () => self::build($visitorId, $userId)->toArray(),
        );

        return self::fromArray($data);
    }

    /**
     * @return array{verticals: array<int, float>, brands: array<int, float>, priceLow: int|null, priceHigh: int|null, viewed: list<int>, ordered: list<int>, searches: list<string>}
     */
    public function toArray(): array
    {
        return [
            'verticals' => $this->verticals,
            'brands' => $this->brands,
            'priceLow' => $this->priceLow,
            'priceHigh' => $this->priceHigh,
            'viewed' => $this->viewed,
            'ordered' => $this->ordered,
            'searches' => $this->searches,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            verticals: (array) ($data['verticals'] ?? []),
            brands: (array) ($data['brands'] ?? []),
            priceLow: isset($data['priceLow']) ? (int) $data['priceLow'] : null,
            priceHigh: isset($data['priceHigh']) ? (int) $data['priceHigh'] : null,
            viewed: array_values(array_map('intval', (array) ($data['viewed'] ?? []))),
            ordered: array_values(array_map('intval', (array) ($data['ordered'] ?? []))),
            searches: array_values(array_map('strval', (array) ($data['searches'] ?? []))),
        );
    }

    public static function build(?string $visitorId, ?int $userId): self
    {
        $visitorIds = $userId !== null ? InsightVisitor::where('user_id', $userId)->pluck('id')->all() : [];
        if ($visitorId !== null) {
            $visitorIds[] = $visitorId;
        }

        $events = InsightEvent::query()
            ->where('created_at', '>=', now()->subDays(self::DAYS))
            ->whereIn('type', [...array_keys(self::WEIGHTS), 'search'])
            ->where(function ($q) use ($visitorIds, $userId) {
                $q->whereIn('visitor_id', array_values(array_unique($visitorIds)));
                if ($userId !== null) {
                    $q->orWhere('user_id', $userId);
                }
            })
            ->latest('created_at')->latest('id')
            ->limit(self::EVENT_LIMIT)
            ->get(['type', 'subject_type', 'subject_id', 'search_query', 'meta', 'created_at']);

        if ($events->isEmpty()) {
            return new self;
        }

        // Which products each event points at
        $listingIds = [];
        foreach ($events as $event) {
            if ($event->type === 'order_placed') {
                array_push($listingIds, ...array_map('intval', (array) ($event->meta['listing_ids'] ?? [])));
            }
        }
        $productOfListing = $listingIds === [] ? [] : Listing::query()
            ->join('product_variants', 'product_variants.id', '=', 'listings.product_variant_id')
            ->whereIn('listings.id', array_unique($listingIds))
            ->pluck('product_variants.product_id', 'listings.id')->map(fn ($id) => (int) $id)->all();

        /** @var array<int, list<int>> $productsByEvent */
        $productsByEvent = [];
        foreach ($events as $i => $event) {
            $productsByEvent[$i] = match ($event->type) {
                'product_view' => $event->subject_type === 'product' ? [(int) $event->subject_id] : [],
                'add_to_cart', 'checkout_started' => isset($event->meta['product_id']) ? [(int) $event->meta['product_id']] : [],
                'order_placed' => array_values(array_unique(array_filter(array_map(
                    fn ($id) => $productOfListing[(int) $id] ?? 0,
                    (array) ($event->meta['listing_ids'] ?? []),
                )))),
                default => [],
            };
        }

        $products = Product::query()->whereIn('id', array_unique(array_merge(...array_values($productsByEvent ?: [[]]))))
            ->get(['id', 'vertical_id', 'brand_id', 'min_price'])->keyBy('id');

        // Browsing a category counts for each of its product types
        $categoryIds = $events->where('type', 'category_view')->where('subject_type', 'category')->pluck('subject_id')->unique()->all();
        $verticalsOfCategory = $categoryIds === [] ? collect() : Vertical::query()->whereIn('category_id', $categoryIds)->get(['id', 'category_id'])->groupBy('category_id');

        $verticals = [];
        $brands = [];
        $prices = [];
        $viewed = [];
        $ordered = [];
        $searches = [];
        $now = now();

        foreach ($events as $i => $event) {
            if ($event->type === 'search') {
                if (filled($event->search_query) && count($searches) < 5 && ! in_array(mb_strtolower((string) $event->search_query), $searches, true)) {
                    $searches[] = mb_strtolower((string) $event->search_query);
                }

                continue;
            }

            $ageDays = max(0, $event->created_at?->diffInSeconds($now) ?? 0) / 86400;
            $weight = self::WEIGHTS[$event->type] * 0.5 ** ($ageDays / self::HALF_LIFE_DAYS);

            if ($event->type === 'category_view') {
                $ids = $event->subject_type === 'vertical'
                    ? [(int) $event->subject_id]
                    : $verticalsOfCategory->get((int) $event->subject_id, collect())->pluck('id')->map(fn ($id) => (int) $id)->all();
                foreach ($ids as $id) {
                    $verticals[$id] = ($verticals[$id] ?? 0) + $weight / max(1, count($ids));
                }

                continue;
            }

            foreach ($productsByEvent[$i] as $productId) {
                $product = $products->get($productId);
                if ($product === null) {
                    continue;
                }
                $verticals[$product->vertical_id] = ($verticals[$product->vertical_id] ?? 0) + $weight;
                $brands[$product->brand_id] = ($brands[$product->brand_id] ?? 0) + $weight;
                if ($product->min_price !== null && in_array($event->type, ['product_view', 'add_to_cart'], true)) {
                    $prices[] = (int) $product->min_price;
                }
                if ($event->type === 'product_view' && ! in_array($productId, $viewed, true)) {
                    $viewed[] = $productId;
                }
                if ($event->type === 'order_placed') {
                    $ordered[] = $productId;
                }
            }
        }

        arsort($verticals);
        arsort($brands);
        [$low, $high] = self::middleHalf($prices);

        return new self($verticals, $brands, $low, $high, $viewed, array_values(array_unique($ordered)), $searches);
    }

    /**
     * The middle half of a list of prices (from the lower to the upper quartile).
     *
     * @param  list<int>  $prices
     * @return array{0: int|null, 1: int|null}
     */
    private static function middleHalf(array $prices): array
    {
        if ($prices === []) {
            return [null, null];
        }
        sort($prices);
        $n = count($prices);

        return [$prices[(int) floor(($n - 1) * 0.25)], $prices[(int) ceil(($n - 1) * 0.75)]];
    }
}
