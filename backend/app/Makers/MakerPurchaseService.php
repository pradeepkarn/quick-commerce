<?php

namespace App\Makers;

use App\Makers\Models\Maker;
use App\Makers\Models\MakerLedgerEntry;
use App\Makers\Models\MakerListing;
use App\Makers\Models\MakerOrderItem;
use App\Makers\Models\MakerPurchaseOrder;
use App\Makers\Models\MakerPurchaseOrderLine;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Buying from makers (docs/prompts/artisan-makers.md, A3). A purchase order goes raised → being made → sent → received
 * → QC passed (bought: purchase voucher, payment held) or QC failed. The payment is held until the customer's return
 * window closes after delivery, never later than 44 days after the goods reached us; every customer return goes back
 * to the maker as a purchase return (debit note), taken off what we owe them.
 */
class MakerPurchaseService
{
    public function __construct(private readonly MakerAlerts $alerts) {}

    /**
     * After an order is placed: one purchase order per maker for their lines not on a purchase order yet.
     *
     * @return list<MakerPurchaseOrder>
     */
    public function raiseForOrder(string $orderId): array
    {
        $items = MakerOrderItem::query()
            ->whereIn('order_item_id', OrderItem::query()->select('id')->whereIn('seller_order_id', SellerOrder::withoutGlobalScopes()->select('id')->where('order_id', $orderId)))
            ->whereNotIn('id', MakerPurchaseOrderLine::query()->whereNotNull('maker_order_item_id')->select('maker_order_item_id'))
            ->with('orderItem')
            ->get();

        // A5c: a package collected from the maker's own address is shipped by them: its own purchase order
        $direct = function (MakerOrderItem $item): ?string {
            $maker = Maker::find($item->maker_id);
            $sellerOrder = SellerOrder::withoutGlobalScopes()->find($item->orderItem->seller_order_id);
            if ($maker === null || $sellerOrder === null || ! MakerPackagePickup::shipsFromThem($maker)) {
                return null;
            }

            return $sellerOrder->sellerSnapshot()->pickup->fingerprint() === MakerPackagePickup::snapshotFor($maker)->fingerprint()
                ? (string) $sellerOrder->id : null;
        };

        $raised = [];
        foreach ($items->groupBy(fn (MakerOrderItem $item) => $item->maker_id.'|'.($direct($item) ?? '')) as $key => $makerItems) {
            [$makerId, $sellerOrderId] = explode('|', (string) $key, 2);
            $po = DB::transaction(function () use ($makerId, $makerItems, $orderId, $sellerOrderId) {
                $po = MakerPurchaseOrder::create([
                    'number' => DocumentNumbers::next('MPO'),
                    'maker_id' => (int) $makerId,
                    'status' => 'raised',
                    'order_id' => $orderId,
                    'seller_order_id' => $sellerOrderId !== '' ? $sellerOrderId : null,
                    'ships_direct' => $sellerOrderId !== '',
                ]);
                foreach ($makerItems as $item) {
                    $po->lines()->create([
                        'maker_order_item_id' => $item->id,
                        'listing_id' => $item->orderItem->listing_id,
                        'title' => trim($item->orderItem->title.' '.($item->orderItem->variant_title ?? '')),
                        'qty' => $item->qty,
                        'unit_payout_paise' => $item->unit_payout_paise,
                    ]);
                }
                $po->update(['total_paise' => $po->lines()->get()->sum(fn (MakerPurchaseOrderLine $l) => $l->totalPaise())]);

                return $po;
            });
            $raised[] = $po;
            $this->alerts->purchaseOrderRaised($po);
        }

        return $raised;
    }

    /**
     * The customer's package was cancelled: its purchase orders not yet sent to us are cancelled too. One already on its
     * way or received is left as it is (it becomes stock); the owner sees it on the purchase order.
     */
    public function cancelForSellerOrder(string $sellerOrderId): int
    {
        $poIds = MakerPurchaseOrderLine::query()
            ->whereHas('makerOrderItem.orderItem', fn ($q) => $q->where('seller_order_id', $sellerOrderId))
            ->pluck('purchase_order_id')->unique();

        $cancelled = 0;
        foreach (MakerPurchaseOrder::whereIn('id', $poIds)->whereIn('status', ['raised', 'in_production'])->get() as $po) {
            $this->moveTo($po, 'cancelled', "The customer's order was cancelled.");
            $cancelled++;
        }

        return $cancelled;
    }

    /**
     * A5c: the customer's package the maker packed was picked up by the courier (shipped): the goods are bought then,
     * with no receiving or QC at the seller. Purchase voucher and the payment held as for any purchase.
     *
     * @return int purchase orders booked
     */
    public function shippedDirect(string $sellerOrderId): int
    {
        $booked = 0;
        $pos = MakerPurchaseOrder::with('lines')->where('seller_order_id', $sellerOrderId)->where('ships_direct', true)
            ->whereIn('status', ['raised', 'in_production', 'dispatched'])->get();
        foreach ($pos as $po) {
            DB::transaction(function () use ($po) {
                $po->update(['status' => 'received', 'dispatched_at' => $po->dispatched_at ?? now(), 'received_at' => now()]);
                $this->buy($po->fresh(['lines']) ?? $po, 'Shipped by the maker straight to the customer (no receiving or QC at the seller).');
            });
            $booked++;
        }

        return $booked;
    }

    /** Admin orders pieces from a maker for stock, at today's price and payout. */
    public function raiseForStock(MakerListing $link, int $qty, int $adminId): MakerPurchaseOrder
    {
        if ($qty < 1 || $qty > 1000) {
            throw new DomainException('Enter how many pieces (1 to 1000).');
        }
        if ($link->maker->status !== Maker::ACTIVE) {
            throw new DomainException('Only an active maker can be sent a purchase order.');
        }
        $payout = app(MakerProductService::class)->breakdownFor($link->listing)['payout'];

        return DB::transaction(function () use ($link, $qty, $adminId, $payout) {
            $po = MakerPurchaseOrder::create([
                'number' => DocumentNumbers::next('MPO'),
                'maker_id' => $link->maker_id,
                'status' => 'raised',
                'total_paise' => $qty * $payout,
                'created_by_admin_id' => $adminId,
            ]);
            $po->lines()->create([
                'listing_id' => $link->listing_id,
                'title' => (string) ($link->listing->variant->product->title ?? $link->listing->sku),
                'qty' => $qty,
                'unit_payout_paise' => $payout,
            ]);

            return $po;
        });
    }

    /**
     * The maker on their own page (A4c): "being made", or "sent" with the courier and tracking number they type.
     * Only for their own purchase orders still open. Throws a MakerText key when refused.
     */
    public function markByMaker(Maker $maker, MakerPurchaseOrder $po, string $status, ?string $courier = null, ?string $tracking = null): void
    {
        if ($po->maker_id !== $maker->id) {
            abort(404);
        }
        if (! in_array($po->status, MakerPurchaseOrder::MAKER_OPEN, true) || ! in_array($status, ['in_production', 'dispatched'], true) || ! $po->canMoveTo($status)) {
            throw new DomainException('not_editable');
        }
        $courier = trim(strip_tags((string) $courier));
        $tracking = trim(strip_tags((string) $tracking));
        if ($status === 'dispatched' && ! $po->ships_direct && mb_strlen($courier) < 2) {
            throw new DomainException('need_courier');
        }

        $this->moveTo($po, $status);
        $extra = ['updated_by' => 'maker'];
        if ($status === 'dispatched') {
            $extra += ['courier_name' => mb_substr($courier, 0, 80), 'tracking_number' => $tracking !== '' ? mb_substr($tracking, 0, 80) : null];
        }
        $po->refresh()->update($extra);
        if ($status === 'dispatched') {
            $po->ships_direct ? $this->alerts->packageHandedOver($po) : $this->alerts->purchaseOrderSent($po);
        }
    }

    public function moveTo(MakerPurchaseOrder $po, string $status, ?string $note = null): void
    {
        DB::transaction(function () use ($po, $status, $note) {
            /** @var MakerPurchaseOrder $po */
            $po = MakerPurchaseOrder::with('lines')->lockForUpdate()->findOrFail($po->id);
            if (! $po->canMoveTo($status)) {
                throw new DomainException('A purchase order that is "'.(MakerPurchaseOrder::STATUSES[$po->status] ?? $po->status).'" can\'t become "'.(MakerPurchaseOrder::STATUSES[$status] ?? $status).'".');
            }

            match ($status) {
                'dispatched' => $po->update(['status' => 'dispatched', 'dispatched_at' => now()]),
                'received' => $po->update(['status' => 'received', 'received_at' => now()]),
                'qc_passed' => $this->buy($po, $note),
                'qc_failed' => $this->failQc($po, $note),
                'cancelled' => $po->update(['status' => 'cancelled', 'cancelled_at' => now(), 'qc_note' => $note]),
                default => $po->update(['status' => $status]),
            };
        });
    }

    /**
     * QC passed: the goods are ours. Purchase voucher, and one held purchase per line on the maker's account (stock is
     * due at once: there is no customer return to wait for).
     */
    protected function buy(MakerPurchaseOrder $po, ?string $note): void
    {
        $receivedAt = $po->received_at ?? now();
        $po->update(['status' => 'qc_passed', 'qc_at' => now(), 'qc_note' => $note, 'voucher_number' => DocumentNumbers::next('PV')]);

        foreach ($po->lines as $line) {
            $forStock = $line->maker_order_item_id === null;
            MakerLedgerEntry::create([
                'maker_id' => $po->maker_id,
                'type' => MakerLedgerEntry::PURCHASE,
                'amount_paise' => $line->totalPaise(),
                'purchase_order_id' => $po->id,
                'purchase_order_line_id' => $line->id,
                'status' => $forStock ? MakerLedgerEntry::DUE : MakerLedgerEntry::ON_HOLD,
                'due_at' => $forStock ? now() : null,
                'cap_at' => $receivedAt->copy()->addDays(MakerLedgerEntry::CAP_DAYS),
            ]);
        }
    }

    protected function failQc(MakerPurchaseOrder $po, ?string $note): void
    {
        if (blank($note)) {
            throw new DomainException('Say what failed QC, so the maker can fix it.');
        }
        $po->update(['status' => 'qc_failed', 'qc_at' => now(), 'qc_note' => $note]);
        DB::afterCommit(fn () => $this->alerts->qcFailed($po->fresh() ?? $po));
    }

    /**
     * The daily job: a held purchase becomes due once the customer's return window has closed after delivery, or at the
     * 44-day cap, whichever comes first.
     */
    public function releaseDue(?CarbonInterface $now = null): int
    {
        $now ??= now();
        $windowDays = (int) config('returns.default_return_window_days', 7);
        $released = 0;

        MakerLedgerEntry::query()->where('type', MakerLedgerEntry::PURCHASE)->where('status', MakerLedgerEntry::ON_HOLD)
            ->with('line.makerOrderItem.orderItem.sellerOrder')
            ->each(function (MakerLedgerEntry $entry) use ($now, $windowDays, &$released) {
                $sellerOrder = $entry->line?->makerOrderItem?->orderItem?->sellerOrder;
                $windowClosed = $sellerOrder?->delivered_at !== null
                    && in_array($sellerOrder->status, [SellerOrderStatus::Delivered, SellerOrderStatus::PartiallyDelivered, SellerOrderStatus::PartiallyRefunded, SellerOrderStatus::Refunded], true)
                    && $sellerOrder->delivered_at->copy()->addDays($windowDays)->lessThanOrEqualTo($now);
                $capReached = $entry->cap_at !== null && $entry->cap_at->lessThanOrEqualTo($now);

                if ($windowClosed || $capReached) {
                    $entry->update(['status' => MakerLedgerEntry::DUE, 'due_at' => $now]);
                    $released++;
                }
            });

        return $released;
    }

    /**
     * A purchase return: pieces of this line came back from the customer. A debit note takes them off what we owe the
     * maker (from their next payment if this one was already paid).
     */
    public function recordReturn(MakerPurchaseOrderLine $line, int $qty, ?int $adminId, ?string $note = null): MakerLedgerEntry
    {
        return DB::transaction(function () use ($line, $qty, $adminId, $note) {
            /** @var MakerPurchaseOrderLine $line */
            $line = MakerPurchaseOrderLine::with('purchaseOrder')->lockForUpdate()->findOrFail($line->id);
            if ($line->purchaseOrder->status !== 'qc_passed') {
                throw new DomainException('Only goods we bought (QC passed) can be returned to the maker.');
            }
            if ($qty < 1 || $line->returned_qty + $qty > $line->qty) {
                throw new DomainException('Return between 1 and '.($line->qty - $line->returned_qty).' piece(s) of this line.');
            }
            $line->update(['returned_qty' => $line->returned_qty + $qty]);

            return MakerLedgerEntry::create([
                'maker_id' => $line->purchaseOrder->maker_id,
                'type' => MakerLedgerEntry::PURCHASE_RETURN,
                'amount_paise' => -($qty * $line->unit_payout_paise),
                'purchase_order_id' => $line->purchase_order_id,
                'purchase_order_line_id' => $line->id,
                'document_number' => DocumentNumbers::next('DN'),
                'note' => $note ?: "{$qty} × {$line->title} returned by the customer",
                'recorded_by_admin_id' => $adminId,
            ]);
        });
    }

    /**
     * A customer return reached us: each of its maker lines goes back to the maker as a purchase return.
     *
     * @param  array<int, int>  $unitsByOrderItem  order item id => units returned
     */
    public function returnReceived(array $unitsByOrderItem): int
    {
        $count = 0;
        foreach ($unitsByOrderItem as $orderItemId => $units) {
            $line = MakerPurchaseOrderLine::query()
                ->whereHas('makerOrderItem', fn ($q) => $q->where('order_item_id', $orderItemId))
                ->whereHas('purchaseOrder', fn ($q) => $q->where('status', 'qc_passed'))
                ->first();
            if ($line === null) {
                continue;
            }
            $this->recordReturn($line, min($units, $line->qty - $line->returned_qty), null);
            $count++;
        }

        return $count;
    }

    /**
     * Admin paid the maker (UPI or bank, outside the site). Never more than what is due, and only once their payment
     * details are on file.
     */
    public function recordPayment(Maker $maker, int $amountPaise, string $utr, CarbonInterface $paidOn, int $adminId): MakerLedgerEntry
    {
        $utr = strtoupper(trim($utr));
        if (! preg_match('/^[A-Z0-9]{6,64}$/', $utr)) {
            throw new DomainException('Enter the bank or UPI reference (UTR): 6 to 64 letters or digits.');
        }
        if (! $maker->hasPaymentDetails()) {
            throw new DomainException('Add the maker\'s PAN and bank details first.');
        }

        return DB::transaction(function () use ($maker, $amountPaise, $utr, $paidOn, $adminId) {
            Maker::whereKey($maker->id)->lockForUpdate()->first();
            $due = $this->balances($maker)['due'];
            if ($amountPaise < 1 || $amountPaise > $due) {
                throw new DomainException('Pay between ₹0.01 and the ₹'.number_format(max(0, $due) / 100, 2).' that is due now.');
            }
            if (MakerLedgerEntry::where('type', MakerLedgerEntry::PAYMENT)->where('utr', $utr)->exists()) {
                throw new DomainException('A payment with this UTR is already recorded.');
            }

            return MakerLedgerEntry::create([
                'maker_id' => $maker->id,
                'type' => MakerLedgerEntry::PAYMENT,
                'amount_paise' => -$amountPaise,
                'utr' => $utr,
                'paid_on' => $paidOn->toDateString(),
                'recorded_by_admin_id' => $adminId,
            ]);
        });
    }

    /**
     * What Khilauna owes a maker: held (waiting for the return window), due now (held ones released, less purchase
     * returns and payments; below zero the maker owes us, taken from their next purchases) and paid so far.
     *
     * @return array{on_hold: int, due: int, paid: int}
     */
    public function balances(Maker $maker): array
    {
        $rows = MakerLedgerEntry::query()->where('maker_id', $maker->id)
            ->selectRaw('type, status, sum(amount_paise) as total')->groupBy('type', 'status')->get();
        $sum = fn (string $type, ?string $status = null) => (int) $rows->where('type', $type)->when($status !== null, fn ($c) => $c->where('status', $status))->sum('total');

        return [
            'on_hold' => $sum(MakerLedgerEntry::PURCHASE, MakerLedgerEntry::ON_HOLD),
            'due' => $sum(MakerLedgerEntry::PURCHASE, MakerLedgerEntry::DUE) + $sum(MakerLedgerEntry::PURCHASE_RETURN) + $sum(MakerLedgerEntry::PAYMENT),
            'paid' => -$sum(MakerLedgerEntry::PAYMENT),
        ];
    }
}
