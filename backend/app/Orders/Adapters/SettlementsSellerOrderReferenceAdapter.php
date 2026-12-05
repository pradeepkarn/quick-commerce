<?php

namespace App\Orders\Adapters;

use App\Models\CustomerOrder;
use App\Models\CustomerOrderInvoice;
use App\Models\CustomerOrderItem;
use App\Settlements\Contracts\SellerOrderReferenceLookupInterface;
use App\Settlements\DTOs\SellerOrderReferenceDto;

/**
 * Order details for Settlements' exports. A seller's part of an app order is keyed "app:{order id}:{seller id}" (the
 * settlement's seller_order_id); its invoice is that seller's goods invoice.
 */
class SettlementsSellerOrderReferenceAdapter implements SellerOrderReferenceLookupInterface
{
    public function forSellerOrders(array $sellerOrderIds): array
    {
        $parts = [];
        foreach (array_unique($sellerOrderIds) as $key) {
            if (preg_match('/^app:([0-9A-Za-z]{26}):(\d+)$/', (string) $key, $m)) {
                $parts[(string) $key] = [$m[1], (int) $m[2]];
            }
        }
        if ($parts === []) {
            return [];
        }

        $orderIds = array_values(array_unique(array_column($parts, 0)));
        $orders = CustomerOrder::query()->whereIn('id', $orderIds)->get(['id', 'merchant_id', 'order_number', 'created_at', 'delivered_at'])->keyBy('id');
        $invoices = CustomerOrderInvoice::query()
            ->whereIn('customer_order_id', $orderIds)
            ->where('kind', CustomerOrderInvoice::KIND_GOODS)
            ->get(['customer_order_id', 'seller_profile_id', 'invoice_number'])
            ->mapWithKeys(fn (CustomerOrderInvoice $i) => [$i->customer_order_id.':'.$i->seller_profile_id => $i->invoice_number]);

        $refs = [];
        foreach ($parts as $key => [$orderId, $sellerId]) {
            $order = $orders->get($orderId);
            if ($order === null || $order->merchant_id !== $sellerId) {
                continue;
            }
            $refs[$key] = new SellerOrderReferenceDto(
                sellerOrderId: $key,
                orderNumber: $order->order_number,
                invoiceNumber: $invoices->get($orderId.':'.$sellerId),
                placedAt: $order->created_at,
                deliveredAt: $order->delivered_at,
            );
        }

        return $refs;
    }

    public function skusForOrderItems(array $orderItemIds): array
    {
        if ($orderItemIds === []) {
            return [];
        }

        /** @var array<int, string> */
        return CustomerOrderItem::query()
            ->join('listings', 'listings.id', '=', 'customer_order_items.listing_id')
            ->whereIn('customer_order_items.id', array_values(array_unique($orderItemIds)))
            ->pluck('listings.sku', 'customer_order_items.id')
            ->all();
    }
}
