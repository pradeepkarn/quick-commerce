<?php

namespace App\Delivery\Services;

use App\Models\CustomerOrder;
use App\Models\Rider;
use App\Stores\Enums\DeliveryMode;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may deliver an order is decided by the delivery mode snapshotted on the order: a merchant's own riders take
 * that merchant's own-rider orders, platform riders take platform-pool orders from every merchant, and Shadowfax
 * orders go to Shadowfax and never into a rider queue.
 */
final class RiderEligibility
{
    public function allows(Rider $rider, CustomerOrder $order): bool
    {
        if (! $rider->is_active) {
            return false;
        }

        return match ($order->delivery_mode) {
            DeliveryMode::OwnRiders->value => $rider->merchant_id !== null && $rider->merchant_id === (int) $order->merchant_id,
            DeliveryMode::PlatformPool->value => $rider->merchant_id === null,
            default => false,
        };
    }

    /**
     * Limit an order query to the orders this rider may see and claim.
     *
     * @param  Builder<CustomerOrder>  $orders
     * @return Builder<CustomerOrder>
     */
    public function scope(Builder $orders, Rider $rider): Builder
    {
        return $rider->merchant_id === null
            ? $orders->where('delivery_mode', DeliveryMode::PlatformPool->value)
            : $orders->where('delivery_mode', DeliveryMode::OwnRiders->value)->where('merchant_id', $rider->merchant_id);
    }
}
