<?php

namespace App\Orders\Adapters;

use App\Helpdesk\Contracts\CustomerOrderLookupInterface;
use App\Helpdesk\DTOs\CustomerOrderRef;
use App\Models\CustomerOrder;

/**
 * A customer's app orders, for linking a support ticket to one.
 */
class HelpdeskCustomerOrderLookupAdapter implements CustomerOrderLookupInterface
{
    public function findForCustomer(int $userId, string $orderNumber): ?CustomerOrderRef
    {
        $order = CustomerOrder::query()
            ->with('items')
            ->where('user_id', $userId)
            ->where('order_number', $orderNumber)
            ->first();

        return $order ? $this->toRef($order) : null;
    }

    public function recentForCustomer(int $userId, int $limit = 20): array
    {
        return array_values(CustomerOrder::query()
            ->with('items')
            ->where('user_id', $userId)
            ->latest()
            ->limit($limit)
            ->get()
            ->map(fn (CustomerOrder $order) => $this->toRef($order))
            ->all());
    }

    protected function toRef(CustomerOrder $order): CustomerOrderRef
    {
        return new CustomerOrderRef(
            orderId: (string) $order->id,
            orderNumber: $order->order_number,
            placedAt: format_datetime($order->created_at),
            summary: AppOrderSummary::of($order->items),
        );
    }
}
