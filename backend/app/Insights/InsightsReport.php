<?php

namespace App\Insights;

use App\Insights\Models\InsightEvent;
use App\Insights\Models\InsightVisitor;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\Vertical;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only numbers for Admin → Insights (docs/prompts/visitor-insights.md, T2). A report covers one period, given in
 * Indian time; only visitors who allowed personalisation are in it.
 */
class InsightsReport
{
    public const TOP = 20;

    private const ORDER_SCAN_LIMIT = 5000;

    public readonly CarbonImmutable $from;

    public readonly CarbonImmutable $to;

    public readonly string $timezone;

    /**
     * @param  string  $fromDate  Y-m-d, Indian time
     * @param  string  $toDate  Y-m-d, Indian time, included
     */
    public function __construct(string $fromDate, string $toDate)
    {
        $this->timezone = (string) config('app.display_timezone', 'Asia/Kolkata');
        $from = CarbonImmutable::parse($fromDate, $this->timezone)->startOfDay();
        $to = CarbonImmutable::parse($toDate, $this->timezone)->endOfDay();
        if ($to->lessThan($from)) {
            [$from, $to] = [$to->startOfDay(), $from->endOfDay()];
        }
        $this->from = $from->utc();
        $this->to = $to->utc();
    }

    /**
     * @return Builder<InsightEvent>
     */
    public function events(?string $type = null): Builder
    {
        return InsightEvent::query()
            ->whereBetween('created_at', [$this->from, $this->to])
            ->when($type !== null, fn (Builder $q) => $q->where('type', $type))
            // Orders an admin marked as test or archived are left out of the numbers
            ->where(fn (Builder $q) => $q->where('type', '!=', 'order_placed')->orWhereNull('meta')->orWhereNotIn(
                'meta->order_id',
                fn ($hidden) => $hidden->select('id')->from('orders')->whereNotNull('admin_state'),
            ));
    }

    /**
     * Real orders placed in the period by every customer, from the orders themselves, not from tracking: an order is
     * a business record, so it counts whether or not the customer allowed tracking. Online orders never paid (left at
     * the payment page) are not orders; test and archived orders stay out (the Order model hides them).
     *
     * @return array{placed: int, cancelled: int}
     */
    public function shopOrders(): array
    {
        $orders = Order::query()
            ->whereBetween('placed_at', [$this->from, $this->to])
            ->where('status', '!=', OrderStatus::PendingPayment->value)
            ->where(fn (Builder $q) => $q->where('payment_method', '!=', PaymentMethod::Online->value)
                ->orWhere('payment_status', PaymentStatus::Completed->value));

        return [
            'placed' => (clone $orders)->count(),
            'cancelled' => (clone $orders)->where('status', OrderStatus::Cancelled->value)->count(),
        ];
    }

    /**
     * @return array{visitors: int, page_views: int, product_views: int, searches: int, add_to_cart: int, orders: int}
     */
    public function totals(): array
    {
        $counts = $this->events()->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type');

        return [
            'visitors' => (int) $this->events()->distinct()->count('visitor_id'),
            'page_views' => (int) ($counts['page_view'] ?? 0),
            'product_views' => (int) ($counts['product_view'] ?? 0),
            'searches' => (int) ($counts['search'] ?? 0),
            'add_to_cart' => (int) ($counts['add_to_cart'] ?? 0),
            'orders' => (int) ($counts['order_placed'] ?? 0),
        ];
    }

    /**
     * Every day of the period (Indian time), with its visitors and page views; days with nothing show 0.
     *
     * @return list<array{date: string, visitors: int, page_views: int}>
     */
    public function daily(): array
    {
        [$day, $offset] = $this->localDateSql();
        $rows = $this->events()->toBase()
            ->selectRaw($day.' as day, count(distinct visitor_id) as visitors, sum(case when type = \'page_view\' then 1 else 0 end) as page_views', [$offset])
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $days = [];
        for ($d = $this->from->setTimezone($this->timezone)->startOfDay(); $d->lessThanOrEqualTo($this->to); $d = $d->addDay()) {
            $key = $d->format('Y-m-d');
            $row = $rows->get($key);
            $days[] = ['date' => $key, 'visitors' => (int) ($row->visitors ?? 0), 'page_views' => (int) ($row->page_views ?? 0)];
            if (count($days) > 400) {
                break;
            }
        }

        return $days;
    }

    /**
     * Visitors seen in the period by device, and by where they first came from.
     *
     * @return array{devices: array<string, int>, sources: array<string, int>, campaigns: list<array{source: string, medium: string, campaign: string, visitors: int}>}
     */
    public function audience(): array
    {
        $visitors = fn () => InsightVisitor::query()->whereIn('id', $this->events()->select('visitor_id'));

        $devices = $visitors()->selectRaw("coalesce(device, 'unknown') as device, count(*) as total")->groupBy('device')
            ->orderByDesc('total')->pluck('total', 'device')->map(fn ($n) => (int) $n)->all();

        $sources = [];
        foreach ($visitors()->get(['referrer', 'utm_source']) as $visitor) {
            $source = $visitor->utm_source !== null ? $visitor->utm_source : self::sourceName($visitor->referrer);
            $sources[$source] = ($sources[$source] ?? 0) + 1;
        }
        arsort($sources);

        $campaigns = $visitors()->toBase()->whereNotNull('utm_source')
            ->selectRaw("utm_source, coalesce(utm_medium, '') as utm_medium, coalesce(utm_campaign, '') as utm_campaign, count(*) as total")
            ->groupBy('utm_source', 'utm_medium', 'utm_campaign')->orderByDesc('total')->limit(self::TOP)->get()
            ->map(fn ($r) => ['source' => (string) $r->utm_source, 'medium' => (string) $r->utm_medium, 'campaign' => (string) $r->utm_campaign, 'visitors' => (int) $r->total])
            ->values()->all();

        return ['devices' => $devices, 'sources' => array_slice($sources, 0, self::TOP, true), 'campaigns' => array_values($campaigns)];
    }

    /**
     * Most viewed products, with unique visitors, add-to-carts and orders.
     *
     * @return list<array{product: Product|null, product_id: int, views: int, visitors: int, carts: int, orders: int}>
     */
    public function topProducts(): array
    {
        $views = $this->events('product_view')->toBase()->where('subject_type', 'product')
            ->selectRaw('subject_id, count(*) as views, count(distinct visitor_id) as visitors')
            ->groupBy('subject_id')->orderByDesc('views')->limit(self::TOP)->get();

        $ids = $views->pluck('subject_id')->map(fn ($id) => (int) $id)->all();
        $carts = $this->cartsByProduct();
        $orders = $this->ordersByProduct();
        $products = Product::query()->with('variants:id,product_id,upid,qc_status')->whereIn('id', $ids)->get(['id', 'title', 'slug'])->keyBy('id');

        return array_values($views->map(fn ($row) => [
            'product' => $products->get((int) $row->subject_id),
            'product_id' => (int) $row->subject_id,
            'views' => (int) $row->views,
            'visitors' => (int) $row->visitors,
            'carts' => $carts[(int) $row->subject_id] ?? 0,
            'orders' => $orders[(int) $row->subject_id] ?? 0,
        ])->all());
    }

    /**
     * Products added to the cart in the period that were not ordered in it, most added first.
     *
     * @return list<array{product: Product|null, product_id: int, carts: int, orders: int}>
     */
    public function cartedNotOrdered(): array
    {
        $orders = $this->ordersByProduct();
        $rows = [];
        foreach ($this->cartsByProduct() as $productId => $carts) {
            $ordered = $orders[$productId] ?? 0;
            if ($carts > $ordered) {
                $rows[$productId] = ['product_id' => $productId, 'carts' => $carts, 'orders' => $ordered];
            }
        }
        uasort($rows, fn ($a, $b) => ($b['carts'] - $b['orders']) <=> ($a['carts'] - $a['orders']));
        $rows = array_slice($rows, 0, self::TOP, true);

        $products = Product::query()->with('variants:id,product_id,upid,qc_status')->whereIn('id', array_keys($rows))->get(['id', 'title', 'slug'])->keyBy('id');

        return array_values(array_map(fn ($row) => ['product' => $products->get($row['product_id'])] + $row, $rows));
    }

    /**
     * Top searches (lower case), or only those that found nothing.
     *
     * @return list<array{query: string, searches: int, visitors: int, avg_results: float}>
     */
    public function searches(bool $zeroOnly = false): array
    {
        return array_values($this->events('search')->when($zeroOnly, fn (Builder $q) => $q->where('result_count', 0))
            ->toBase()->whereNotNull('search_query')
            ->selectRaw('lower(search_query) as words, count(*) as searches, count(distinct visitor_id) as visitors, avg(result_count) as avg_results')
            ->groupByRaw('lower(search_query)')->orderByDesc('searches')->limit(self::TOP)->get()
            ->map(fn ($r) => ['query' => (string) $r->words, 'searches' => (int) $r->searches, 'visitors' => (int) $r->visitors, 'avg_results' => round((float) $r->avg_results, 1)])
            ->all());
    }

    /**
     * Most browsed categories and verticals.
     *
     * @return list<array{kind: string, name: string, slug: string|null, views: int, visitors: int}>
     */
    public function topCategories(): array
    {
        $rows = $this->events('category_view')->toBase()->whereIn('subject_type', ['category', 'vertical'])
            ->selectRaw('subject_type, subject_id, count(*) as views, count(distinct visitor_id) as visitors')
            ->groupBy('subject_type', 'subject_id')->orderByDesc('views')->limit(self::TOP)->get();

        $categories = Category::query()->whereIn('id', $rows->where('subject_type', 'category')->pluck('subject_id'))->get(['id', 'name', 'slug'])->keyBy('id');
        $verticals = Vertical::query()->whereIn('id', $rows->where('subject_type', 'vertical')->pluck('subject_id'))->get(['id', 'name', 'slug'])->keyBy('id');

        return array_values($rows->map(function ($r) use ($categories, $verticals) {
            $model = $r->subject_type === 'category' ? $categories->get((int) $r->subject_id) : $verticals->get((int) $r->subject_id);

            return [
                'kind' => (string) $r->subject_type,
                'name' => $model !== null ? (string) $model->name : 'Removed #'.$r->subject_id,
                'slug' => $model?->slug,
                'views' => (int) $r->views,
                'visitors' => (int) $r->visitors,
            ];
        })->all());
    }

    /**
     * Visitors in the period who did each step on the way to an order. Each step counts visitors who did it in the
     * period, whether or not they did the step before here.
     *
     * @return list<array{step: string, label: string, visitors: int}>
     */
    public function funnel(): array
    {
        $count = fn (string $type) => (int) $this->events($type)->distinct()->count('visitor_id');

        return [
            ['step' => 'product_view', 'label' => 'Viewed a product', 'visitors' => $count('product_view')],
            ['step' => 'add_to_cart', 'label' => 'Added to cart', 'visitors' => $count('add_to_cart')],
            ['step' => 'checkout_started', 'label' => 'Started checkout', 'visitors' => $count('checkout_started')],
            ['step' => 'order_placed', 'label' => 'Placed an order', 'visitors' => $count('order_placed')],
        ];
    }

    /**
     * A short name for where a visitor came from.
     */
    public static function sourceName(?string $referrer): string
    {
        if ($referrer === null || $referrer === '') {
            return 'Direct';
        }
        $host = strtolower((string) parse_url($referrer, PHP_URL_HOST));
        $host = preg_replace('/^(www|m|l|lm)\./', '', $host) ?? $host;

        return match (true) {
            str_contains($host, 'google.') => 'Google',
            str_contains($host, 'bing.') => 'Bing',
            str_contains($host, 'instagram.') => 'Instagram',
            str_contains($host, 'facebook.') || $host === 'fb.com' => 'Facebook',
            str_contains($host, 'whatsapp.') || $host === 'wa.me' => 'WhatsApp',
            str_contains($host, 'youtube.') || $host === 'youtu.be' => 'YouTube',
            str_contains($host, 'pinterest.') => 'Pinterest',
            $host === 't.co' || str_contains($host, 'twitter.') || $host === 'x.com' => 'X (Twitter)',
            default => $host !== '' ? $host : 'Direct',
        };
    }

    /**
     * Add-to-cart events per product: the product is in the event's details.
     *
     * @return array<int, int>
     */
    private function cartsByProduct(): array
    {
        $productId = "json_extract(meta, '$.product_id')";

        return $this->events('add_to_cart')->whereNotNull('meta')
            ->selectRaw("{$productId} as product_id, count(*) as total")
            ->groupByRaw($productId)->pluck('total', 'product_id')
            ->mapWithKeys(fn ($total, $id) => [(int) $id => (int) $total])
            ->except([0])->all();
    }

    /**
     * Orders per product in the period: orders list the listings bought, and each listing belongs to one product.
     *
     * @return array<int, int>
     */
    private function ordersByProduct(): array
    {
        $listingsPerOrder = $this->events('order_placed')->latest('id')->limit(self::ORDER_SCAN_LIMIT)->pluck('meta')
            ->map(fn ($meta) => array_values(array_unique(array_map('intval', (array) (is_array($meta) ? ($meta['listing_ids'] ?? []) : [])))));

        $listingIds = $listingsPerOrder->flatten()->unique()->values()->all();
        if ($listingIds === []) {
            return [];
        }

        $productOf = Listing::query()->join('product_variants', 'product_variants.id', '=', 'listings.product_variant_id')
            ->whereIn('listings.id', $listingIds)->pluck('product_variants.product_id', 'listings.id');

        $orders = [];
        foreach ($listingsPerOrder as $ids) {
            $products = array_unique(array_filter(array_map(fn ($id) => (int) ($productOf[$id] ?? 0), $ids)));
            foreach ($products as $productId) {
                $orders[$productId] = ($orders[$productId] ?? 0) + 1;
            }
        }

        return $orders;
    }

    /**
     * SQL for the Indian-time date (Y-m-d) of created_at, and the value for its one placeholder.
     *
     * @return array{0: literal-string, 1: string|int}
     */
    private function localDateSql(): array
    {
        $minutes = (int) round(CarbonImmutable::now($this->timezone)->getOffset() / 60);

        return match (DB::connection()->getDriverName()) {
            'sqlite' => ['date(created_at, ?)', ($minutes >= 0 ? '+' : '').$minutes.' minutes'],
            'pgsql' => ["to_char(created_at + (? || ' minutes')::interval, 'YYYY-MM-DD')", (string) $minutes],
            default => ['date(date_add(created_at, interval ? minute))', $minutes],
        };
    }
}
