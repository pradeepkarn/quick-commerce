<?php

namespace App\Orders\Adapters;

use App\Helpdesk\Contracts\SellerOrderLookupInterface;
use App\Helpdesk\DTOs\SellerOrderRef;
use App\Models\CustomerOrder;
use Illuminate\Database\Eloquent\Builder;

/**
 * A seller's part of app orders, for linking a support ticket to one. A seller's part is the order's items from that
 * seller's listings, known as "app:{order id}:{seller id}" (the same key as the seller's settlement).
 */
class HelpdeskSellerOrderLookupAdapter implements SellerOrderLookupInterface
{
    public static function key(string $orderId, int $sellerProfileId): string
    {
        return "app:{$orderId}:{$sellerProfileId}";
    }

    public function findForSeller(int $sellerProfileId, string $sellerOrderId): ?SellerOrderRef
    {
        if (! preg_match('/^app:([0-9A-Za-z]{26}):(\d+)$/', $sellerOrderId, $m) || (int) $m[2] !== $sellerProfileId) {
            return null;
        }

        $order = $this->ordersOf($sellerProfileId)->whereKey($m[1])->first();

        return $order ? $this->toRef($order, $sellerProfileId) : null;
    }

    public function recentForSeller(int $sellerProfileId, int $limit = 30): array
    {
        return array_values($this->ordersOf($sellerProfileId)
            ->latest()
            ->limit($limit)
            ->get()
            ->map(fn (CustomerOrder $order) => $this->toRef($order, $sellerProfileId))
            ->all());
    }

    public function forOrder(string $orderId): array
    {
        $order = CustomerOrder::query()->with('items')->find($orderId);
        if (! $order) {
            return [];
        }

        return [$this->toRef($order, $order->merchant_id)];
    }

    /** @return Builder<CustomerOrder> */
    private function ordersOf(int $sellerProfileId): Builder
    {
        return CustomerOrder::query()
            ->with('items')
            ->where('merchant_id', $sellerProfileId);
    }

    private function toRef(CustomerOrder $order, int $sellerProfileId): SellerOrderRef
    {
        return new SellerOrderRef(
            sellerOrderId: self::key((string) $order->id, $sellerProfileId),
            sellerProfileId: $sellerProfileId,
            orderId: (string) $order->id,
            orderNumber: $order->order_number,
            placedAt: format_datetime($order->created_at),
            summary: AppOrderSummary::of($order->items),
        );
    }
}
