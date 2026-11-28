<?php

namespace App\Orders\Services;

use App\Orders\Contracts\SellerOrderStatusLookupInterface;
use App\Orders\DTOs\SellerOrderStatusDto;
use App\Orders\Models\CustomerRefund;
use App\Orders\Models\SellerOrder;

class SellerOrderStatusLookupService implements SellerOrderStatusLookupInterface
{
    public function getSellerOrderStatus(string $sellerOrderId): ?SellerOrderStatusDto
    {
        $sellerOrder = SellerOrder::find($sellerOrderId);

        if (! $sellerOrder) {
            return null;
        }

        return new SellerOrderStatusDto(
            sellerOrderId: (string) $sellerOrder->id,
            sellerProfileId: (int) $sellerOrder->seller_profile_id,
            status: $sellerOrder->status->value,
            orderId: (string) $sellerOrder->order_id,
            deliveredAt: $sellerOrder->delivered_at,
            cancelledAt: $sellerOrder->cancelled_at,
            placedAt: $sellerOrder->placed_at,
            deliveryFeePaise: max(0, (int) $sellerOrder->delivery_fee - (int) CustomerRefund::where('seller_order_id', $sellerOrder->id)->sum('delivery_fee_paise')),
            deliveryGstRate: (int) $sellerOrder->delivery_fee > 0 ? $sellerOrder->deliveryTax()['rate'] : 0.0,
        );
    }
}
