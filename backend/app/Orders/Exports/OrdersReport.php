<?php

namespace App\Orders\Exports;

use App\Exports\Contracts\ExportReport;
use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;
use App\Exports\Support\Cell;
use App\Orders\Contracts\OrderShipmentExportLookupInterface;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use Illuminate\Support\LazyCollection;

/**
 * One row per item on the seller's orders placed in the range. Buyer details stop at city, state and pincode.
 */
class OrdersReport implements ExportReport
{
    public function __construct(
        private OrderShipmentExportLookupInterface $shipments,
    ) {}

    public function label(): string
    {
        return 'Orders';
    }

    public function description(): string
    {
        return 'One row per item ordered: SKU, quantity, price, GST, payment type, where it ships, courier and status dates.';
    }

    public function options(): array
    {
        return ['exclude_cancelled' => 'Leave out cancelled orders'];
    }

    public function headings(): array
    {
        return [
            'Order number', 'Seller order ID', 'Order date', 'Status', 'Invoice number', 'Invoice date', 'SKU', 'UPID',
            'Product', 'Variant', 'Qty', 'MRP', 'Unit price', 'Line total', 'Coupon discount', 'Coupon funded by', 'HSN',
            'GST rate', 'GST amount', 'Payment type', 'Ship to city', 'Ship to state', 'Ship to pincode', 'Courier', 'AWB',
            'Confirmed on', 'Packed on', 'Shipped on', 'Delivered on', 'Cancelled on', 'Cancellation reason', 'Cancelled by',
        ];
    }

    public function rows(ExportScope $scope, ExportFilters $filters): iterable
    {
        $chunkSize = (int) config('exports.chunk_size', 500);

        $sellerOrders = $scope->apply(SellerOrder::query())
            ->visibleToSeller()
            ->with(['order:id,order_number,delivery_address,delivery_state,payment_method', 'items'])
            ->whereBetween('placed_at', [$filters->startUtc(), $filters->endUtc()])
            ->when($filters->option('exclude_cancelled'), fn ($q) => $q->where('status', '!=', SellerOrderStatus::Cancelled->value))
            ->lazyById($chunkSize);

        foreach ($sellerOrders->chunk($chunkSize) as $chunk) {
            /** @var LazyCollection<int, SellerOrder> $chunk */
            $chunk = $chunk->collect();
            $shipments = $this->shipments->forwardShipmentsForSellerOrders($chunk->map(fn (SellerOrder $so) => (string) $so->id)->values()->all());

            foreach ($chunk as $sellerOrder) {
                $order = $sellerOrder->order;
                $address = (array) $order->delivery_address;
                $shipment = $shipments[(string) $sellerOrder->id] ?? null;

                foreach ($sellerOrder->items as $item) {
                    /** @var OrderItem $item */
                    yield [
                        $order->order_number,
                        (string) $sellerOrder->id,
                        Cell::dateTime($sellerOrder->placed_at),
                        Cell::label($sellerOrder->status),
                        $sellerOrder->invoice_number,
                        Cell::date($sellerOrder->invoice_date, convert: false),
                        $item->sku,
                        $item->upid,
                        $item->title,
                        $item->variant_title,
                        $item->qty,
                        Cell::money($item->mrp),
                        Cell::money($item->unit_price),
                        Cell::money($item->line_total),
                        Cell::money((int) $item->getAttribute('coupon_discount_amount')),
                        $item->getAttribute('coupon_funded_by') ? ucfirst((string) $item->getAttribute('coupon_funded_by')) : null,
                        $item->hsn_code,
                        rtrim(rtrim(number_format((float) $item->gst_rate, 2, '.', ''), '0'), '.'),
                        Cell::money($item->gst_amount),
                        $order->payment_method === PaymentMethod::CashOnDelivery ? 'COD' : 'Prepaid',
                        $address['city'] ?? null,
                        $order->delivery_state,
                        $address['pincode'] ?? null,
                        $shipment?->courier,
                        $shipment?->awb,
                        Cell::dateTime($sellerOrder->confirmed_at),
                        Cell::dateTime($sellerOrder->packed_at),
                        Cell::dateTime($sellerOrder->shipped_at),
                        Cell::dateTime($sellerOrder->delivered_at),
                        Cell::dateTime($sellerOrder->cancelled_at),
                        $sellerOrder->cancellation_reason,
                        $sellerOrder->cancelled_by_type ? ucfirst($sellerOrder->cancelled_by_type) : null,
                    ];
                }
            }
        }
    }
}
