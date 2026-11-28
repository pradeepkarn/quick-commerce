<?php

namespace App\Insights;

use App\Insights\Models\InsightVisitor;
use App\Orders\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Finds the visitors a segment's rules match (docs/prompts/visitor-insights.md, T3). All conditions must match.
 *
 * Rules: days (1–365), conditions (up to three: event, scope any/category/vertical/product, scope_id, min times),
 * no_order (no order in those days), customers_only (signed-in customers).
 */
class SegmentQuery
{
    public const EVENTS = [
        'product_view' => 'Viewed a product',
        'category_view' => 'Browsed a category',
        'search' => 'Searched',
        'search_zero' => 'Searched and found nothing',
        'add_to_cart' => 'Added to cart',
        'add_to_wishlist' => 'Saved to wishlist',
        'checkout_started' => 'Started checkout',
        'order_placed' => 'Placed an order',
    ];

    /** Events that can be narrowed to a category, a product type or a product */
    public const SCOPED = ['product_view', 'category_view', 'add_to_cart', 'add_to_wishlist'];

    public const SCOPES = ['any' => 'Anything', 'category' => 'In a category', 'vertical' => 'Of a product type', 'product' => 'A product'];

    /**
     * Ready-made segments admin can add with one click.
     *
     * @return list<array{name: string, rules: array<string, mixed>}>
     */
    public static function examples(): array
    {
        return [
            ['name' => 'Left something in the cart (7 days)', 'rules' => ['days' => 7, 'conditions' => [['event' => 'add_to_cart', 'scope' => 'any', 'scope_id' => null, 'min' => 1]], 'no_order' => true, 'customers_only' => false]],
            ['name' => 'Viewed 3+ products, no order (30 days)', 'rules' => ['days' => 30, 'conditions' => [['event' => 'product_view', 'scope' => 'any', 'scope_id' => null, 'min' => 3]], 'no_order' => true, 'customers_only' => false]],
            ['name' => 'Searched, found nothing (30 days)', 'rules' => ['days' => 30, 'conditions' => [['event' => 'search_zero', 'scope' => 'any', 'scope_id' => null, 'min' => 1]], 'no_order' => false, 'customers_only' => false]],
        ];
    }

    /**
     * Rules with every value in range, whatever was posted.
     *
     * @param  array<string, mixed>  $rules
     * @return array{days: int, conditions: list<array{event: string, scope: string, scope_id: int|null, min: int}>, no_order: bool, customers_only: bool}
     */
    public static function normalise(array $rules): array
    {
        $conditions = [];
        foreach (array_slice((array) ($rules['conditions'] ?? []), 0, 3) as $condition) {
            if (! is_array($condition) || ! array_key_exists((string) ($condition['event'] ?? ''), self::EVENTS)) {
                continue;
            }
            $event = (string) $condition['event'];
            $scope = in_array($event, self::SCOPED, true) && array_key_exists((string) ($condition['scope'] ?? 'any'), self::SCOPES) ? (string) $condition['scope'] : 'any';
            $scopeId = $scope !== 'any' && is_numeric($condition['scope_id'] ?? null) ? (int) $condition['scope_id'] : null;
            if ($event === 'category_view' && $scope === 'product') {
                $scope = 'any';
            }
            $conditions[] = [
                'event' => $event,
                'scope' => $scopeId === null ? 'any' : $scope,
                'scope_id' => $scopeId,
                'min' => max(1, min(1000, (int) ($condition['min'] ?? 1))),
            ];
        }

        return [
            'days' => max(1, min(365, (int) ($rules['days'] ?? 30))),
            'conditions' => $conditions,
            'no_order' => (bool) ($rules['no_order'] ?? false),
            'customers_only' => (bool) ($rules['customers_only'] ?? false),
        ];
    }

    /**
     * The visitors that match, with their customer.
     *
     * @param  array<string, mixed>  $rules
     * @return Builder<InsightVisitor>
     */
    public function visitors(array $rules): Builder
    {
        $rules = self::normalise($rules);
        $since = now()->subDays($rules['days']);

        $query = InsightVisitor::query();

        foreach ($rules['conditions'] as $condition) {
            $query->whereIn('id', function (QueryBuilder $q) use ($condition, $since) {
                $q->select('visitor_id')->from('insight_events')->where('created_at', '>=', $since);
                $this->applyCondition($q, $condition);
                $q->groupBy('visitor_id')->havingRaw('count(*) >= ?', [$condition['min']]);
            });
        }

        if ($rules['no_order']) {
            $query->whereNotIn('id', fn (QueryBuilder $q) => $q->select('visitor_id')->from('insight_events')
                ->where('type', 'order_placed')->where('created_at', '>=', $since));
            $query->where(fn (Builder $q) => $q->whereNull('user_id')->orWhereNotIn('user_id', fn (QueryBuilder $o) => $o->select('user_id')->from('orders')
                ->where('created_at', '>=', $since)->where('status', '!=', OrderStatus::PendingPayment->value)));
        }

        if ($rules['customers_only']) {
            $query->whereNotNull('user_id');
        }

        return $query;
    }

    /**
     * How many visitors and how many different customers match.
     *
     * @param  array<string, mixed>  $rules
     * @return array{visitors: int, customers: int}
     */
    public function count(array $rules): array
    {
        $query = $this->visitors($rules);

        return [
            'visitors' => (clone $query)->count(),
            'customers' => (int) (clone $query)->whereNotNull('user_id')->distinct()->count('user_id'),
        ];
    }

    /**
     * @param  array{event: string, scope: string, scope_id: int|null, min: int}  $condition
     */
    private function applyCondition(QueryBuilder $q, array $condition): void
    {
        $id = $condition['scope_id'];

        if ($condition['event'] === 'search_zero') {
            $q->where('type', 'search')->where('result_count', 0);

            return;
        }
        $q->where('type', $condition['event']);
        if ($condition['scope'] === 'any' || $id === null) {
            return;
        }

        $productsOfVertical = fn (QueryBuilder $p) => $p->select('id')->from('products')->where('vertical_id', $id);
        $productsOfCategory = fn (QueryBuilder $p) => $p->select('products.id')->from('products')
            ->join('verticals', 'verticals.id', '=', 'products.vertical_id')->where('verticals.category_id', $id);

        match ($condition['event']) {
            'product_view', 'add_to_wishlist' => $q->where('subject_type', 'product')->when(
                $condition['scope'] === 'product',
                fn (QueryBuilder $w) => $w->where('subject_id', $id),
                fn (QueryBuilder $w) => $w->whereIn('subject_id', $condition['scope'] === 'vertical' ? $productsOfVertical : $productsOfCategory),
            ),
            'category_view' => $condition['scope'] === 'vertical'
                ? $q->where('subject_type', 'vertical')->where('subject_id', $id)
                : $q->where(fn (QueryBuilder $w) => $w->where(fn (QueryBuilder $c) => $c->where('subject_type', 'category')->where('subject_id', $id))
                    ->orWhere(fn (QueryBuilder $v) => $v->where('subject_type', 'vertical')->whereIn('subject_id', fn (QueryBuilder $s) => $s->select('id')->from('verticals')->where('category_id', $id)))),
            'add_to_cart' => $q->whereIn('subject_id', function (QueryBuilder $l) use ($condition, $id) {
                $l->select('listings.id')->from('listings')->join('product_variants', 'product_variants.id', '=', 'listings.product_variant_id');
                match ($condition['scope']) {
                    'product' => $l->where('product_variants.product_id', $id),
                    'vertical' => $l->join('products', 'products.id', '=', 'product_variants.product_id')->where('products.vertical_id', $id),
                    default => $l->join('products', 'products.id', '=', 'product_variants.product_id')
                        ->join('verticals', 'verticals.id', '=', 'products.vertical_id')->where('verticals.category_id', $id),
                };
            }),
            default => null,
        };
    }

    /**
     * A CSV cell that a spreadsheet will not run as a formula.
     */
    public static function csvSafe(?string $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
