<?php

namespace App\Orders\Services;

use App\Orders\Contracts\OrderItemsFeeLookupInterface;
use App\Orders\DTOs\OrderItemFeeContextDto;
use App\Orders\Models\Order;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;

class OrderItemsFeeLookupService implements OrderItemsFeeLookupInterface
{
    /**
     * @return array<int, OrderItemFeeContextDto>
     */
    public function getOrderItemsForFeeCalculation(string $orderId): array
    {
        $order = Order::with([
            'sellerOrders.sellerProfile',
            'sellerOrders.items.variant.product',
            'sellerOrders.items.listing.variant.product',
        ])->find($orderId);

        if (! $order) {
            return [];
        }

        $dtos = [];
        foreach ($order->sellerOrders as $sellerOrder) {
            foreach ($sellerOrder->items as $item) {
                $dtos[] = $this->buildDto($item, $sellerOrder, $order);
            }
        }

        return $dtos;
    }

    /**
     * @param  array<int, int>  $excludeOrderItemIds
     * @return array<int, OrderItemFeeContextDto>
     */
    public function getUnprocessedOrderItemsForBackfill(array $excludeOrderItemIds = [], ?int $limit = null): array
    {
        $query = OrderItem::query()
            ->with([
                'sellerOrder.order',
                'sellerOrder.sellerProfile',
                'variant.product',
                'listing.variant.product',
            ])
            ->when(! empty($excludeOrderItemIds), fn ($q) => $q->whereNotIn('id', $excludeOrderItemIds))
            ->orderBy('id');

        if ($limit !== null) {
            $query->limit($limit);
        }

        $items = $query->get();
        $dtos = [];

        foreach ($items as $item) {
            $dtos[] = $this->buildDto($item, $item->sellerOrder, $item->sellerOrder->order);
        }

        return $dtos;
    }

    private function buildDto(OrderItem $item, SellerOrder $sellerOrder, Order $order): OrderItemFeeContextDto
    {
        $sellerProfile = $sellerOrder->sellerProfile;

        // Resolve vertical
        $verticalId = $item->variant?->product->vertical_id
            ?? $item->listing?->variant?->product->vertical_id;

        // Charged weight in kg, as couriers bill it: the packed weight or the box size (L × W × H ÷ divisor), whichever is
        // more. The seller pays Khilauna's flat shipping rate on it (docs/prompts/settlement-pricing.md)
        $variant = $item->variant ?? $item->listing?->variant;
        $weightKg = $variant?->weight;
        if ($weightKg !== null && $weightKg > 20) {
            $weightKg /= 1000; // entered in grams
        }
        $dims = is_array($variant?->dimensions) ? $variant->dimensions : [];
        $volume = (float) ($dims['length'] ?? 0) * (float) ($dims['width'] ?? 0) * (float) ($dims['height'] ?? 0);
        if ($volume > 0) {
            $volumetricKg = $volume / max(1, (int) config('shipping.volumetric_divisor', 5000));
            $weightKg = max((float) ($weightKg ?? 0), $volumetricKg);
        }

        // Resolve pickup state & pincode
        $sellerPickupState = $sellerOrder->seller_pickup_state
            ?: ($sellerProfile?->pickup_state);
        $sellerPickupPincode = $sellerProfile?->pickup_postal_code;

        // Resolve delivery state & pincode from order snapshot
        $deliveryState = $order->delivery_state
            ?: ($order->delivery_address['state'] ?? null);
        $deliveryPincode = $order->delivery_address['pincode'] ?? null;

        $sellerHasPan = $sellerProfile !== null && ! empty($sellerProfile->pan);
        $paymentMethod = $order->payment_method->value;
        $placedAt = $order->placed_at ?? $sellerOrder->placed_at ?? $order->created_at ?? now();

        return new OrderItemFeeContextDto(
            orderItemId: (int) $item->id,
            sellerOrderId: (string) $sellerOrder->id,
            orderId: (string) $order->id,
            sellerProfileId: (int) $sellerOrder->seller_profile_id,
            // The seller's part: settlement pricing builds Khilauna's shipping into the price
            unitPricePaise: max(0, (int) $item->unit_price - (int) $item->unit_logistics_paise),
            qty: (int) $item->qty,
            gstRate: (float) $item->gst_rate,
            verticalId: $verticalId ? (int) $verticalId : null,
            weightKg: $weightKg !== null ? (float) $weightKg : null,
            sellerPickupState: $sellerPickupState,
            sellerPickupPincode: $sellerPickupPincode,
            deliveryState: $deliveryState,
            deliveryPincode: $deliveryPincode,
            paymentMethod: $paymentMethod,
            sellerHasPan: $sellerHasPan,
            placedAt: $placedAt,
            unitLogisticsPaise: (int) $item->unit_logistics_paise,
        );
    }
}
