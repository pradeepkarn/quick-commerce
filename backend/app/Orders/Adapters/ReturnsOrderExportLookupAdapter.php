<?php

namespace App\Orders\Adapters;

use App\Orders\Models\CustomerRefund;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Returns\Contracts\ReturnsOrderExportLookupInterface;
use App\Returns\DTOs\ExportOrderItemDto;
use App\Returns\DTOs\ExportRefundDto;
use Illuminate\Contracts\Database\Query\Builder;

class ReturnsOrderExportLookupAdapter implements ReturnsOrderExportLookupInterface
{
    public function sellerOrderIdsQuery(int $sellerProfileId): Builder
    {
        return SellerOrder::query()->where('seller_profile_id', $sellerProfileId)->select('id')->toBase();
    }

    public function orderNumbers(array $sellerOrderIds): array
    {
        if ($sellerOrderIds === []) {
            return [];
        }

        $numbers = [];

        SellerOrder::query()
            ->with('order:id,order_number')
            ->whereIn('id', array_values(array_unique($sellerOrderIds)))
            ->get(['id', 'order_id'])
            ->each(function (SellerOrder $sellerOrder) use (&$numbers) {
                $numbers[(string) $sellerOrder->id] = (string) $sellerOrder->order->order_number;
            });

        return $numbers;
    }

    public function orderItems(array $orderItemIds): array
    {
        if ($orderItemIds === []) {
            return [];
        }

        $items = [];

        OrderItem::query()
            ->whereIn('id', array_values(array_unique($orderItemIds)))
            ->get(['id', 'sku', 'title', 'variant_title'])
            ->each(function (OrderItem $item) use (&$items) {
                $items[$item->id] = new ExportOrderItemDto($item->id, $item->sku, $item->title, $item->variant_title);
            });

        return $items;
    }

    public function refunds(array $refundIds): array
    {
        if ($refundIds === []) {
            return [];
        }

        $refunds = [];

        CustomerRefund::query()
            ->whereIn('id', array_values(array_unique($refundIds)))
            ->get(['id', 'amount_paise', 'status', 'paid_at'])
            ->each(function (CustomerRefund $refund) use (&$refunds) {
                $refunds[(string) $refund->id] = new ExportRefundDto((string) $refund->id, $refund->amount_paise, $refund->status->label(), $refund->paid_at);
            });

        return $refunds;
    }
}
