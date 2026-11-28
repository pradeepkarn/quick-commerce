<?php

namespace App\Orders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Orders\Models\CreditNote;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Support\GstStateCodes;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

/**
 * Printable tax invoices and credit notes, for the seller who issued them and the customer who received them.
 * Neither exists before the invoice number is issued (when the shipment is created).
 */
class TaxDocumentController extends Controller
{
    public function sellerInvoice(SellerOrder $sellerOrder): View
    {
        $this->ensureSellerOwns((int) $sellerOrder->seller_profile_id);

        return $this->invoiceView($sellerOrder, route('seller.orders.show', $sellerOrder->id));
    }

    public function sellerCreditNote(CreditNote $creditNote): View
    {
        $this->ensureSellerOwns($creditNote->seller_profile_id);

        return $this->creditNote($creditNote, route('seller.orders.show', $creditNote->seller_order_id));
    }

    public function customerInvoice(string $order, SellerOrder $sellerOrder): View
    {
        $this->ensureCustomerOwns($sellerOrder, $order);

        return $this->invoiceView($sellerOrder, route('orders.show', $order));
    }

    public function customerCreditNote(string $order, CreditNote $creditNote): View
    {
        $this->ensureCustomerOwns($creditNote->sellerOrder, $order);

        return $this->creditNote($creditNote, route('orders.show', $order));
    }

    /**
     * The printable tax invoice. Callers check who may see it (seller, customer, or the artisan who packs the parcel on
     * the seller's behalf, A5c).
     */
    public function invoiceView(SellerOrder $sellerOrder, string $backUrl): View
    {
        abort_if(empty($sellerOrder->invoice_number), 404);

        $sellerOrder->loadMissing(['order', 'items', 'sellerProfile']);

        $lines = $sellerOrder->items->map(function (OrderItem $item) {
            $total = $item->invoicedTotalPaise();
            $gst = $item->invoicedGstPaise();

            return [
                'item' => $item,
                'total' => $total,
                'gst' => $gst,
                'taxable' => $total - $gst,
                'seller_discount' => $item->sellerFundsCoupon() ? (int) $item->coupon_discount_amount : 0,
                'platform_discount' => $item->sellerFundsCoupon() ? 0 : (int) $item->coupon_discount_amount,
            ];
        });

        // The delivery charge, part of the same supply and taxed like the principal item (docs/prompts/delivery-charges.md)
        $delivery = null;
        if ((int) $sellerOrder->delivery_fee > 0) {
            $tax = $sellerOrder->deliveryTax();
            $gst = $sellerOrder->deliveryGstPaise();
            $delivery = ['total' => (int) $sellerOrder->delivery_fee, 'gst' => $gst, 'taxable' => (int) $sellerOrder->delivery_fee - $gst, 'rate' => $tax['rate'], 'hsn' => $tax['hsn']];
        }

        return view('orders.invoice', [
            'sellerOrder' => $sellerOrder,
            'lines' => $lines,
            'delivery' => $delivery,
            'totals' => [
                'total' => (int) $lines->sum('total') + (int) ($delivery['total'] ?? 0),
                'gst' => (int) $lines->sum('gst') + (int) ($delivery['gst'] ?? 0),
                'taxable' => (int) $lines->sum('taxable') + (int) ($delivery['taxable'] ?? 0),
                'platform_discount' => (int) $lines->sum('platform_discount'),
            ],
            'interState' => $sellerOrder->isInterStateSupply(),
            'creditNotes' => CreditNote::where('seller_order_id', $sellerOrder->id)->orderBy('created_at')->get(),
            'backUrl' => $backUrl,
            'supplier' => $sellerOrder->invoiceSupplier(),
            'recipient' => $this->recipient($sellerOrder),
        ]);
    }

    private function creditNote(CreditNote $creditNote, string $backUrl): View
    {
        $creditNote->load(['items.orderItem', 'sellerOrder.order', 'sellerOrder.sellerProfile']);
        $sellerOrder = $creditNote->sellerOrder;

        return view('orders.credit-note', [
            'note' => $creditNote,
            'sellerOrder' => $sellerOrder,
            'backUrl' => $backUrl,
            'supplier' => $sellerOrder->invoiceSupplier(),
            'recipient' => $this->recipient($sellerOrder),
        ]);
    }

    /**
     * The customer's name and delivery address (both bill-to and ship-to); never the phone number.
     *
     * @return array{name: string, lines: list<string>, state: string}
     */
    private function recipient(SellerOrder $sellerOrder): array
    {
        $address = (array) $sellerOrder->order->delivery_address;
        $state = (string) $sellerOrder->order->delivery_state;

        return [
            'name' => (string) ($address['name'] ?? 'Customer'),
            'lines' => array_values(array_filter([
                $address['address_line'] ?? ($address['line'] ?? null),
                $address['locality'] ?? null,
                collect([$address['city'] ?? null, GstStateCodes::label($state), $address['pincode'] ?? null])->filter()->join(', '),
            ], fn ($line) => is_string($line) && trim($line) !== '')),
            'state' => $state,
        ];
    }

    private function ensureSellerOwns(int $sellerProfileId): void
    {
        $user = auth()->user();
        $seller = $user instanceof User ? $user->sellerProfile : null;

        abort_unless($seller && $seller->id === $sellerProfileId, 404);
    }

    private function ensureCustomerOwns(SellerOrder $sellerOrder, string $orderNumber): void
    {
        $order = $sellerOrder->order;

        abort_unless($order->order_number === $orderNumber && Gate::allows('view', $order), 404);
    }
}
