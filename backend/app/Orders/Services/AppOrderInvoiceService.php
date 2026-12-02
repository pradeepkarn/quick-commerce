<?php

namespace App\Orders\Services;

use App\Models\CustomerOrder;
use App\Models\CustomerOrderCreditNote;
use App\Models\CustomerOrderInvoice;
use App\Models\CustomerOrderItem;
use App\Models\CustomerOrderRefund;
use App\Models\InvoiceSequence;
use App\Models\Listing;
use App\Models\Product;
use App\Sellers\Contracts\SellerTaxDetailsLookupInterface;
use App\Support\GstStateCodes;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * GST tax invoices for a delivered app order (config/invoices.php):
 *
 * - one per seller for its goods: the seller is the supplier, each item at the price the customer saw, with its
 *   product type's HSN code and GST rate. Coupons are paid by the platform, so they don't change the seller's invoice.
 * - one from the platform (OriginItems) for its delivery, small-cart and handling fees, at the fees' GST rate.
 *
 * Prices include GST: taxable value = price × 100 / (100 + rate). Supplier and customer in the same state pay CGST and
 * SGST (half each); otherwise IGST. Issued once, at delivery, and saved line by line as issued.
 */
class AppOrderInvoiceService
{
    public function __construct(private readonly SellerTaxDetailsLookupInterface $sellers) {}

    /**
     * @return list<CustomerOrderInvoice> the order's invoices (existing ones are returned as they are)
     */
    public function issueForDelivered(CustomerOrder $order): array
    {
        if ($order->status !== 'delivered') {
            return [];
        }

        $order->loadMissing('items');
        $date = $order->delivered_at ?? now();
        $recipient = $this->recipient($order);
        $sellerOf = Listing::query()->whereIn('id', $order->items->pluck('listing_id'))->pluck('seller_profile_id', 'id');
        $products = Product::query()->with('vertical')->whereIn('id', $order->items->pluck('product_id'))->get()->keyBy('id');

        $invoices = [];
        foreach ($order->items->groupBy(fn (CustomerOrderItem $item) => (int) ($sellerOf[$item->listing_id] ?? 0)) as $sellerId => $items) {
            if ($sellerId === 0) {
                continue;
            }
            $tax = $this->sellers->getSellerTaxDetails((int) $sellerId);
            $supplier = [
                'legal_name' => $tax->legalName ?? 'Seller '.$sellerId,
                'gstin' => $tax?->gstin,
                'address' => $tax->address ?? '',
                'state' => $tax->state ?? '',
            ];
            $lines = array_values($items->map(function (CustomerOrderItem $item) use ($products) {
                $product = $products->get($item->product_id);
                $rate = (float) ($product->vertical->gst_rate ?? 0);

                return $this->line(
                    description: (string) ($item->product_snapshot['name'] ?? $product->title ?? 'Item'),
                    detail: isset($item->variant_snapshot['label']) ? (string) $item->variant_snapshot['label'] : null,
                    code: $product?->vertical?->hsn_code,
                    qty: (int) $item->qty,
                    rate: $rate,
                    total: (int) $item->line_total,
                );
            })->all());

            $invoices[] = $this->issue($order, CustomerOrderInvoice::KIND_GOODS, (int) $sellerId, 'seller:'.$sellerId,
                (string) config('invoices.goods_prefix', 'SP'), $supplier, $recipient, $lines, $date);
        }

        $feeLines = [];
        $feeRate = (float) config('invoices.fees.gst_rate', 18);
        foreach ((array) ($order->bill_snapshot['lines'] ?? []) as $billLine) {
            $code = is_array($billLine) ? (string) ($billLine['code'] ?? '') : '';
            $amount = is_array($billLine) ? (int) ($billLine['amount'] ?? 0) : 0;
            if ($amount > 0 && array_key_exists($code, (array) config('invoices.fees.sac', []))) {
                $feeLines[] = $this->line(
                    description: (string) config("invoices.fees.labels.{$code}", $code),
                    detail: null,
                    code: (string) config("invoices.fees.sac.{$code}"),
                    qty: null,
                    rate: $feeRate,
                    total: $amount,
                );
            }
        }
        if ($feeLines !== []) {
            /** @var array{legal_name: string, gstin: string|null, address: string, state: string} $platform */
            $platform = (array) config('invoices.platform');
            $invoices[] = $this->issue($order, CustomerOrderInvoice::KIND_FEES, null, 'platform',
                (string) config('invoices.fees_prefix', 'SF'), $platform, $recipient, $feeLines, $date);
        }

        return $invoices;
    }

    /**
     * Indian financial year (from 1 April, India time): 25 Oct 2026 → "2627".
     */
    public static function financialYear(CarbonInterface $date): string
    {
        $local = $date->copy()->setTimezone('Asia/Kolkata');
        $start = (int) $local->format('n') >= 4 ? (int) $local->format('Y') : (int) $local->format('Y') - 1;

        return substr((string) $start, 2).substr((string) ($start + 1), 2);
    }

    /**
     * @param  array{legal_name: string, gstin: string|null, address: string, state: string}  $supplier
     * @param  array{name: string, lines: list<string>, state: string}  $recipient
     * @param  list<array{description: string, detail: string|null, code: string|null, qty: int|null, rate: float, taxable: int, gst: int, total: int}>  $lines
     */
    private function issue(CustomerOrder $order, string $kind, ?int $sellerId, string $series, string $prefix, array $supplier, array $recipient, array $lines, CarbonInterface $date): CustomerOrderInvoice
    {
        return DB::transaction(function () use ($order, $kind, $sellerId, $series, $prefix, $supplier, $recipient, $lines, $date) {
            $existing = CustomerOrderInvoice::query()
                ->where('customer_order_id', $order->id)
                ->where('kind', $kind)
                ->where('seller_profile_id', $sellerId)
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                return $existing;
            }

            $supplierCode = GstStateCodes::for($supplier['state']);

            return CustomerOrderInvoice::query()->create([
                'customer_order_id' => $order->id,
                'kind' => $kind,
                'seller_profile_id' => $sellerId,
                'series' => $series,
                'invoice_number' => $this->nextNumber($series, $prefix, $date),
                'invoice_date' => $date->copy()->setTimezone('Asia/Kolkata')->toDateString(),
                'supplier' => $supplier,
                'recipient' => $recipient,
                'lines' => $lines,
                'inter_state' => $supplierCode === null || $supplierCode !== GstStateCodes::for($recipient['state']),
                'taxable_total' => array_sum(array_column($lines, 'taxable')),
                'gst_total' => array_sum(array_column($lines, 'gst')),
                'total' => array_sum(array_column($lines, 'total')),
            ]);
        });
    }

    /**
     * The seller's credit note for items refunded after delivery, against its goods invoice: same supplier,
     * customer and GST rates as the invoice, for the refunded units at the price invoiced. Safe to call twice.
     *
     * @param  array<int, int>  $unitsByItem  order item id => units refunded (all from this invoice's seller)
     */
    public function issueCreditNote(CustomerOrderRefund $refund, CustomerOrderInvoice $invoice, array $unitsByItem): CustomerOrderCreditNote
    {
        /** @var CustomerOrder $order */
        $order = $refund->order()->with('items')->firstOrFail();
        // The invoice's lines are this seller's items in the order's item order (issueForDelivered)
        $sellerOf = Listing::query()->whereIn('id', $order->items->pluck('listing_id'))->pluck('seller_profile_id', 'id');
        $items = $order->items->filter(fn (CustomerOrderItem $item) => (int) ($sellerOf[$item->listing_id] ?? 0) === (int) $invoice->seller_profile_id)->values();

        $lines = [];
        foreach ($items as $index => $item) {
            $units = $unitsByItem[$item->id] ?? 0;
            if ($units <= 0) {
                continue;
            }
            $invoiced = $invoice->lines[$index] ?? null;
            $lines[] = $this->line(
                description: (string) ($invoiced['description'] ?? $item->product_snapshot['name'] ?? 'Item'),
                detail: $invoiced['detail'] ?? (isset($item->variant_snapshot['label']) ? (string) $item->variant_snapshot['label'] : null),
                code: $invoiced['code'] ?? null,
                qty: $units,
                rate: (float) ($invoiced['rate'] ?? 0),
                total: (int) $item->unit_price * $units,
            );
        }

        return DB::transaction(function () use ($refund, $invoice, $order, $lines) {
            $existing = CustomerOrderCreditNote::query()->where('refund_id', $refund->id)->where('invoice_id', $invoice->id)->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing;
            }

            $date = now();
            $series = 'seller:'.$invoice->seller_profile_id.':cn';

            return CustomerOrderCreditNote::query()->create([
                'refund_id' => $refund->id,
                'invoice_id' => $invoice->id,
                'customer_order_id' => $order->id,
                'seller_profile_id' => (int) $invoice->seller_profile_id,
                'series' => $series,
                'credit_note_number' => $this->nextNumber($series, (string) config('invoices.credit_note_prefix', 'SPC'), $date),
                'credit_note_date' => $date->copy()->setTimezone('Asia/Kolkata')->toDateString(),
                'supplier' => $invoice->supplier,
                'recipient' => $invoice->recipient,
                'lines' => $lines,
                'inter_state' => $invoice->inter_state,
                'taxable_total' => array_sum(array_column($lines, 'taxable')),
                'gst_total' => array_sum(array_column($lines, 'gst')),
                'total' => array_sum(array_column($lines, 'total')),
            ]);
        });
    }

    /**
     * The next number in a series for the date's financial year: {prefix}{year}-{00001}. Call inside a transaction.
     */
    private function nextNumber(string $series, string $prefix, CarbonInterface $date): string
    {
        $year = self::financialYear($date);
        InvoiceSequence::query()->firstOrCreate(['series' => $series, 'financial_year' => $year], ['last_sequence' => 0]);
        /** @var InvoiceSequence $sequence */
        $sequence = InvoiceSequence::query()->where('series', $series)->where('financial_year', $year)->lockForUpdate()->firstOrFail();
        $sequence->increment('last_sequence');

        return $prefix.$year.'-'.str_pad((string) $sequence->last_sequence, 5, '0', STR_PAD_LEFT);
    }

    /**
     * @return array{description: string, detail: string|null, code: string|null, qty: int|null, rate: float, taxable: int, gst: int, total: int}
     */
    private function line(string $description, ?string $detail, ?string $code, ?int $qty, float $rate, int $total): array
    {
        $taxable = (int) round($total * 100 / (100 + $rate));

        return [
            'description' => $description,
            'detail' => $detail,
            'code' => $code,
            'qty' => $qty,
            'rate' => $rate,
            'taxable' => $taxable,
            'gst' => $total - $taxable,
            'total' => $total,
        ];
    }

    /**
     * @return array{name: string, lines: list<string>, state: string}
     */
    private function recipient(CustomerOrder $order): array
    {
        $address = $order->address_snapshot;

        return [
            'name' => (string) ($address['receiverName'] ?? 'Customer'),
            'lines' => array_values(array_filter([
                isset($address['houseDetails']) ? (string) $address['houseDetails'] : null,
                isset($address['area']) ? (string) $address['area'] : null,
                trim(($address['city'] ?? '').' '.($address['postalCode'] ?? '')) ?: null,
            ])),
            'state' => (string) ($address['state'] ?? ''),
        ];
    }
}
