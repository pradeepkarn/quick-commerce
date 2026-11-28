<?php

namespace App\Orders\Services;

use App\Orders\Enums\CreditNoteReason;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\CreditNote;
use App\Orders\Models\CreditNoteItem;
use App\Orders\Models\CustomerRefund;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerCreditNoteSequence;
use App\Orders\Models\SellerOrder;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Issues GST credit notes (Section 34) against invoiced seller orders, so returned, undelivered, cancelled, RTO and
 * lost units reduce the seller's taxable sales. A unit is credited at most once, whichever event comes first: an RTO
 * on a prepaid order credits the whole package, and the refund that follows finds nothing left to credit.
 *
 * Each note reverses what the invoice charged for those units (OrderItem::invoicedTotalPaise() and its GST) in proportion, with the
 * last unit taking the rounding, so crediting every unit gives back exactly the invoiced amounts.
 */
class CreditNoteService
{
    /**
     * Credit the units of a refund just created (called inside CustomerRefundService's transaction). When an admin
     * refunded less than the units are worth, the note is scaled down to what was refunded.
     */
    public function forRefund(CustomerRefund $refund, ?float $scale = null): ?CreditNote
    {
        $units = [];
        foreach ($refund->items as $item) {
            $units[(int) $item->order_item_id] = ($units[(int) $item->order_item_id] ?? 0) + (int) $item->units;
        }

        return $this->issue(
            sellerOrderId: $refund->seller_order_id,
            reason: CreditNoteReason::forRefundSource($refund->source_type),
            sourceType: CreditNote::SOURCE_REFUND,
            sourceId: (string) $refund->id,
            units: $units,
            scale: $scale,
            deliveryPaise: (int) $refund->delivery_fee_paise,
        );
    }

    /**
     * Credit every unit not yet credited when an invoiced seller order is cancelled, returned to origin or lost.
     */
    public function forStatus(SellerOrder $sellerOrder, SellerOrderStatus $status): ?CreditNote
    {
        $reason = match ($status) {
            SellerOrderStatus::Cancelled => CreditNoteReason::Cancelled,
            SellerOrderStatus::ReturnedToOrigin => CreditNoteReason::ReturnedToOrigin,
            SellerOrderStatus::LostInTransit => CreditNoteReason::Lost,
            default => null,
        };

        if ($reason === null) {
            return null;
        }

        $units = OrderItem::where('seller_order_id', $sellerOrder->id)->pluck('qty', 'id')->map(fn ($qty) => (int) $qty)->all();

        return $this->issue(
            sellerOrderId: (string) $sellerOrder->id,
            reason: $reason,
            sourceType: CreditNote::SOURCE_STATUS,
            sourceId: $sellerOrder->id.':'.$status->value,
            units: $units,
            // The whole package is undone, delivery with it (docs/prompts/delivery-charges.md)
            deliveryPaise: (int) $sellerOrder->delivery_fee,
        );
    }

    public function deliveryCredited(string $sellerOrderId): bool
    {
        return CreditNoteItem::query()
            ->whereIn('credit_note_id', CreditNote::where('seller_order_id', $sellerOrderId)->select('id'))
            ->whereNull('order_item_id')
            ->exists();
    }

    /**
     * Units of each order item already credited.
     *
     * @return array<int, int>
     */
    public function creditedUnits(string $sellerOrderId): array
    {
        return CreditNoteItem::query()
            ->whereIn('credit_note_id', CreditNote::where('seller_order_id', $sellerOrderId)->select('id'))
            ->whereNotNull('order_item_id')
            ->selectRaw('order_item_id, SUM(units) AS units')
            ->groupBy('order_item_id')
            ->toBase()
            ->pluck('units', 'order_item_id')
            ->mapWithKeys(fn ($units, $id) => [(int) $id => (int) $units])
            ->all();
    }

    /**
     * @param  array<int, int>  $units  order item id => units to credit
     */
    private function issue(string $sellerOrderId, CreditNoteReason $reason, string $sourceType, string $sourceId, array $units, ?float $scale = null, int $deliveryPaise = 0): ?CreditNote
    {
        return DB::transaction(function () use ($sellerOrderId, $reason, $sourceType, $sourceId, $units, $scale, $deliveryPaise) {
            /** @var SellerOrder $sellerOrder */
            $sellerOrder = SellerOrder::with('order')->lockForUpdate()->findOrFail($sellerOrderId);

            // Nothing was invoiced, so there is nothing to credit
            if (empty($sellerOrder->invoice_number)) {
                return null;
            }

            if (CreditNote::where('source_type', $sourceType)->where('source_id', $sourceId)->exists()) {
                return null;
            }

            $items = OrderItem::where('seller_order_id', $sellerOrderId)->whereIn('id', array_keys($units))->get()->keyBy('id');
            $credited = $this->creditedUnits($sellerOrderId);
            $lines = [];

            foreach ($units as $orderItemId => $wanted) {
                /** @var OrderItem|null $item */
                $item = $items->get($orderItemId);
                if (! $item || (int) $item->qty <= 0) {
                    continue;
                }

                $prior = $credited[$orderItemId] ?? 0;
                $count = min((int) $wanted, (int) $item->qty - $prior);
                if ($count <= 0) {
                    continue;
                }

                $total = $this->share($item->invoicedTotalPaise(), (int) $item->qty, $prior, $count);
                $gst = $this->share($item->invoicedGstPaise(), (int) $item->qty, $prior, $count);

                if ($scale !== null && $scale < 1) {
                    $total = (int) round($total * $scale);
                    $gst = (int) round($gst * $scale);
                }

                // Replacement orders are invoiced at ₹0; their units carry nothing to credit
                if ($total <= 0) {
                    continue;
                }

                $lines[] = [
                    'order_item_id' => (int) $item->id,
                    'units' => $count,
                    'hsn_code' => $item->hsn_code,
                    'gst_rate' => (float) $item->gst_rate,
                    'taxable_paise' => $total - $gst,
                    'gst_paise' => $gst,
                    'total_paise' => $total,
                ];
            }

            // The delivery charge on the invoice, credited at most once (a line with no order item)
            if ($deliveryPaise > 0 && ! $this->deliveryCredited($sellerOrderId)) {
                $sellerOrder->loadMissing('items');
                $tax = $sellerOrder->deliveryTax();
                $gst = $sellerOrder->deliveryGstPaise($deliveryPaise);
                $lines[] = [
                    'order_item_id' => null,
                    'units' => 0,
                    'hsn_code' => $tax['hsn'],
                    'gst_rate' => $tax['rate'],
                    'taxable_paise' => $deliveryPaise - $gst,
                    'gst_paise' => $gst,
                    'total_paise' => $deliveryPaise,
                ];
            }

            if ($lines === []) {
                return null;
            }

            $today = now('Asia/Kolkata')->startOfDay();
            $financialYear = SellerOrderFulfillmentService::calculateFinancialYear($today);
            $deliveryState = (string) $sellerOrder->order->delivery_state;

            /** @var CreditNote $note */
            $note = CreditNote::create([
                'credit_note_number' => $this->nextNumber((int) $sellerOrder->seller_profile_id, $financialYear),
                'credit_note_date' => $today->toDateString(),
                'financial_year' => $financialYear,
                'seller_order_id' => $sellerOrder->id,
                'order_id' => $sellerOrder->order_id,
                'seller_profile_id' => (int) $sellerOrder->seller_profile_id,
                'invoice_number' => (string) $sellerOrder->invoice_number,
                'invoice_date' => $sellerOrder->invoice_date,
                'reason' => $reason,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'place_of_supply' => $deliveryState,
                'is_inter_state' => $sellerOrder->isInterStateSupply(),
                'taxable_paise' => array_sum(array_column($lines, 'taxable_paise')),
                'gst_paise' => array_sum(array_column($lines, 'gst_paise')),
                'total_paise' => array_sum(array_column($lines, 'total_paise')),
            ]);

            foreach ($lines as $line) {
                $note->items()->create($line);
            }

            return $note->load('items');
        });
    }

    /**
     * The part of a line amount for $count units after $prior, using cumulative rounding so all units add up exactly.
     */
    private function share(int $lineAmount, int $lineQty, int $prior, int $count): int
    {
        $cumulative = fn (int $units) => $units >= $lineQty ? $lineAmount : intdiv($lineAmount * $units, $lineQty);

        return $cumulative($prior + $count) - $cumulative($prior);
    }

    /**
     * "C{seller}/{FY}/{00001}": its own series per seller per financial year, apart from invoices ("S…").
     */
    private function nextNumber(int $sellerProfileId, string $financialYear): string
    {
        $sequence = SellerCreditNoteSequence::where('seller_profile_id', $sellerProfileId)
            ->where('financial_year', $financialYear)
            ->lockForUpdate()
            ->first();

        if (! $sequence) {
            $sequence = SellerCreditNoteSequence::create([
                'seller_profile_id' => $sellerProfileId,
                'financial_year' => $financialYear,
                'last_sequence' => 0,
            ]);
            $sequence = SellerCreditNoteSequence::whereKey($sequence->id)->lockForUpdate()->firstOrFail();
        }

        $next = $sequence->last_sequence + 1;
        $number = sprintf('C%d/%s/%05d', $sellerProfileId, $financialYear, $next);

        // GST document numbers: at most 16 characters, letters, digits, "-" and "/"
        if (strlen($number) > 16 || ! preg_match('/^[A-Za-z0-9\-\/]+$/', $number)) {
            throw new DomainException("Credit note number '{$number}' breaks the GST numbering rules.");
        }

        $sequence->update(['last_sequence' => $next]);

        return $number;
    }
}
