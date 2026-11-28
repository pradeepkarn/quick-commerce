<?php

namespace App\Orders\Adapters;

use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Settlements\Contracts\SellerOrderReferenceLookupInterface;
use App\Settlements\DTOs\SellerOrderReferenceDto;

class SettlementsSellerOrderReferenceAdapter implements SellerOrderReferenceLookupInterface
{
    public function forSellerOrders(array $sellerOrderIds): array
    {
        if ($sellerOrderIds === []) {
            return [];
        }

        $refs = [];

        SellerOrder::query()
            ->with('order:id,order_number')
            ->whereIn('id', array_values(array_unique($sellerOrderIds)))
            ->get(['id', 'order_id', 'invoice_number', 'placed_at', 'delivered_at'])
            ->each(function (SellerOrder $sellerOrder) use (&$refs) {
                $refs[(string) $sellerOrder->id] = new SellerOrderReferenceDto(
                    sellerOrderId: (string) $sellerOrder->id,
                    orderNumber: (string) $sellerOrder->order->order_number,
                    invoiceNumber: $sellerOrder->invoice_number,
                    placedAt: $sellerOrder->placed_at,
                    deliveredAt: $sellerOrder->delivered_at,
                );
            });

        return $refs;
    }

    public function skusForOrderItems(array $orderItemIds): array
    {
        if ($orderItemIds === []) {
            return [];
        }

        /** @var array<int, string> */
        return OrderItem::query()
            ->whereIn('id', array_values(array_unique($orderItemIds)))
            ->pluck('sku', 'id')
            ->all();
    }
}
