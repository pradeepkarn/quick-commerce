<?php

namespace App\Orders\Exports\Support;

use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;
use App\Orders\Models\CreditNote;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use Illuminate\Support\LazyCollection;

/**
 * Every invoice line dated in the range (by invoice date) and every credit note line dated in it (by credit note
 * date), using the same values as the printed documents. The GST reports add these up their own way.
 */
class GstLines
{
    /**
     * @return LazyCollection<int, GstLine>
     */
    public function between(ExportScope $scope, ExportFilters $filters): LazyCollection
    {
        $from = $filters->from->toDateString();
        $to = $filters->to->toDateString();
        $chunk = (int) config('exports.chunk_size', 500);

        return LazyCollection::make(function () use ($scope, $from, $to, $chunk) {
            $invoiced = $scope->apply(SellerOrder::query())
                ->whereNotNull('invoice_number')
                ->whereBetween('invoice_date', [$from, $to])
                ->with(['order:id,delivery_state', 'items', 'sellerProfile'])
                ->lazyById($chunk);

            foreach ($invoiced as $sellerOrder) {
                /** @var SellerOrder $sellerOrder */
                $interState = $sellerOrder->isInterStateSupply();

                foreach ($sellerOrder->items as $item) {
                    /** @var OrderItem $item */
                    $total = $item->invoicedTotalPaise();
                    if ($total <= 0) {
                        continue;
                    }
                    $gst = $item->invoicedGstPaise();

                    yield new GstLine(
                        month: $sellerOrder->invoice_date?->format('Y-m') ?? '',
                        isCreditNote: false,
                        documentNumber: (string) $sellerOrder->invoice_number,
                        placeOfSupply: (string) $sellerOrder->order->delivery_state,
                        interState: $interState,
                        hsn: $item->hsn_code,
                        rate: (float) $item->gst_rate,
                        units: (int) $item->qty,
                        taxable: $total - $gst,
                        gst: $gst,
                        title: $item->title,
                    );
                }

                // The delivery charge, taxed like the principal item (docs/prompts/delivery-charges.md)
                if ((int) $sellerOrder->delivery_fee > 0) {
                    $tax = $sellerOrder->deliveryTax();
                    $gst = $sellerOrder->deliveryGstPaise();

                    yield new GstLine(
                        month: $sellerOrder->invoice_date?->format('Y-m') ?? '',
                        isCreditNote: false,
                        documentNumber: (string) $sellerOrder->invoice_number,
                        placeOfSupply: (string) $sellerOrder->order->delivery_state,
                        interState: $interState,
                        hsn: $tax['hsn'],
                        rate: $tax['rate'],
                        units: 0,
                        taxable: (int) $sellerOrder->delivery_fee - $gst,
                        gst: $gst,
                        title: 'Delivery charges',
                    );
                }
            }

            $notes = $scope->apply(CreditNote::query())
                ->whereBetween('credit_note_date', [$from, $to])
                ->with('items.orderItem:id,title')
                ->lazyById($chunk);

            /** @var CreditNote $note */
            foreach ($notes as $note) {
                foreach ($note->items as $line) {
                    yield new GstLine(
                        month: $note->credit_note_date->format('Y-m'),
                        isCreditNote: true,
                        documentNumber: $note->credit_note_number,
                        placeOfSupply: $note->place_of_supply,
                        interState: $note->is_inter_state,
                        hsn: $line->hsn_code,
                        rate: $line->gst_rate,
                        units: $line->units,
                        taxable: $line->taxable_paise,
                        gst: $line->gst_paise,
                        title: $line->orderItem !== null ? $line->orderItem->title : 'Delivery charges',
                    );
                }
            }
        });
    }
}
