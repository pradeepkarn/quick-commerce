<?php

namespace App\Shared\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Leaves out records of orders an admin marked as a test order or archived (docs/prompts/order-admin-actions.md), so
 * customers, sellers, reports, payouts and background jobs never see them. Admin screens that must show them use
 * Model::includingHiddenOrders().
 *
 * The model says how it links to an order with HIDDEN_ORDER_LINK:
 *  - 'self': the orders or seller_orders row itself (its own admin_state column);
 *  - a column name holding a seller order id (seller_order_id), checked against seller_orders.admin_state.
 */
trait ExcludesHiddenOrders
{
    public const HIDDEN_ORDERS_SCOPE = 'hidden_orders';

    public static function bootExcludesHiddenOrders(): void
    {
        static::addGlobalScope(self::HIDDEN_ORDERS_SCOPE, function (Builder $query) {
            $model = $query->getModel();
            $table = $model->getTable();
            $link = static::HIDDEN_ORDER_LINK;

            if ($link === 'self') {
                $query->whereNull($table.'.admin_state');

                return;
            }

            // Rows without a seller order (ledger adjustments) always stay
            $query->where(fn (Builder $q) => $q->whereNull($table.'.'.$link)->orWhereNotIn(
                $table.'.'.$link,
                fn ($hidden) => $hidden->select('id')->from('seller_orders')->whereNotNull('admin_state'),
            ));
        });
    }

    /**
     * A query that also finds hidden (test or archived) orders' records: admin screens and the admin actions only.
     *
     * @return Builder<static>
     */
    public static function includingHiddenOrders(): Builder
    {
        return static::query()->withoutGlobalScope(self::HIDDEN_ORDERS_SCOPE);
    }
}
