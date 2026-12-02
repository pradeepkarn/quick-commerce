<?php

namespace App\Orders\Services;

use App\Models\CustomerOrder;
use App\Models\CustomerOrderInvoice;
use App\Models\CustomerOrderItem;
use App\Models\CustomerOrderRefund;
use App\Models\Listing;
use App\Payments\Services\AppOrderPaymentService;
use App\Settlements\Contracts\SellerLedgerServiceInterface;
use App\Settlements\Contracts\SettlementServiceInterface;
use App\Settlements\Services\AppOrderSettlementService;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Refunds for items missing, damaged or wrong on a delivered app order. The seller pays:
 *
 * - the customer gets back what they paid for those units: the price less the units' share of any coupon (coupons
 *   are platform-funded, so the customer paid less than the seller was credited). Online: through the gateway at
 *   once. Cash on delivery: a manual refund the team pays and marks paid.
 * - the seller's ledger reverses the units as if never sold (sale off, fees and taxes back); the next payout holds
 *   the net back, even if this order was already paid out.
 * - the seller issues a GST credit note against its goods invoice.
 */
class AppOrderItemRefunds
{
    public function __construct(
        private readonly AppOrderPaymentService $payments,
        private readonly AppOrderSettlementService $settlements,
        private readonly AppOrderInvoiceService $invoices,
        private readonly SettlementServiceInterface $settlementLookup,
        private readonly SellerLedgerServiceInterface $ledger,
    ) {}

    /**
     * Units of each item already refunded.
     *
     * @return array<int, int> order item id => units
     */
    public function refundedUnits(CustomerOrder $order): array
    {
        $units = [];
        foreach ($order->refunds()->get() as $refund) {
            foreach ($refund->lines as $line) {
                $units[(int) $line['order_item_id']] = ($units[(int) $line['order_item_id']] ?? 0) + (int) $line['qty'];
            }
        }

        return $units;
    }

    /**
     * @param  array<int|string, int|string|null>  $unitsByItem  order item id => units to refund (0 or blank: none)
     *
     * @throws DomainException with a message for the admin when it cannot be refunded
     */
    public function refund(CustomerOrder $order, array $unitsByItem, string $reasonCode, ?string $note, ?int $adminId): CustomerOrderRefund
    {
        if (! array_key_exists($reasonCode, CustomerOrderRefund::REASONS)) {
            throw new DomainException('Choose why the items are refunded.');
        }

        return Cache::lock('app-order-refund:'.$order->id, 30)->block(10, function () use ($order, $unitsByItem, $reasonCode, $note, $adminId) {
            /** @var CustomerOrder $order */
            $order = CustomerOrder::query()->with('items')->findOrFail($order->id);
            if ($order->status !== 'delivered') {
                throw new DomainException('Only a delivered order can have items refunded. Cancel it instead.');
            }

            $lines = $this->lines($order, $unitsByItem);
            $amount = array_sum(array_column($lines, 'refund_amount'));
            if ($amount > $this->payments->refundableAmount($order)) {
                throw new DomainException('That is more than the customer can still get back.');
            }

            // The sellers' settlements and invoices are what the refund reverses: make sure they exist first
            $this->settlements->settleDelivered($order);
            $this->invoices->issueForDelivered($order);
            $sellerIds = array_values(array_unique(array_column($lines, 'seller_profile_id')));
            $invoices = CustomerOrderInvoice::query()->where('customer_order_id', $order->id)
                ->where('kind', CustomerOrderInvoice::KIND_GOODS)->whereIn('seller_profile_id', $sellerIds)->get()->keyBy('seller_profile_id');
            foreach ($sellerIds as $sellerId) {
                if ($this->settlementLookup->getSettlementBySellerOrderId(AppOrderSettlementService::settlementKey((string) $order->id, $sellerId)) === null
                    || ! $invoices->has($sellerId)) {
                    throw new DomainException('The seller has not been settled for this order yet (check Admin -> Fees). Nothing was refunded.');
                }
            }

            // Money first: if the gateway refuses, nothing else is recorded
            $refundId = strtolower((string) Str::ulid());
            $transaction = $this->payments->refundPart($order, $amount, 'rf-'.$refundId, $reasonCode);

            return DB::transaction(function () use ($order, $refundId, $transaction, $reasonCode, $note, $amount, $lines, $adminId, $invoices) {
                $refundedBefore = $this->refundedUnits($order);

                $refund = new CustomerOrderRefund([
                    'customer_order_id' => $order->id,
                    'transaction_id' => $transaction->id,
                    'reason_code' => $reasonCode,
                    'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                    'amount' => $amount,
                    'lines' => $lines,
                    'created_by_admin_id' => $adminId,
                ]);
                $refund->id = $refundId;
                $refund->save();

                $unitsBySeller = [];
                foreach ($lines as $line) {
                    $this->ledger->reverseItemForRefund(
                        AppOrderSettlementService::settlementKey((string) $order->id, $line['seller_profile_id']),
                        $line['order_item_id'],
                        $refundedBefore[$line['order_item_id']] ?? 0,
                        $line['qty'],
                        (int) $order->items->firstWhere('id', $line['order_item_id'])?->qty,
                        $refundId,
                    );
                    $unitsBySeller[$line['seller_profile_id']][$line['order_item_id']] = $line['qty'];
                }

                foreach ($unitsBySeller as $sellerId => $units) {
                    $this->invoices->issueCreditNote($refund, $invoices->get($sellerId), $units);
                }

                return $refund;
            });
        });
    }

    /**
     * What each item's refund is: its units at the price paid, less those units' share of any coupon.
     *
     * @param  array<int|string, int|string|null>  $unitsByItem
     * @return list<array{order_item_id: int, seller_profile_id: int, qty: int, item_value: int, refund_amount: int}>
     */
    private function lines(CustomerOrder $order, array $unitsByItem): array
    {
        $already = $this->refundedUnits($order);
        $sellerOf = Listing::query()->whereIn('id', $order->items->pluck('listing_id'))->pluck('seller_profile_id', 'id');
        $itemsTotal = (int) $order->items->sum('line_total');
        $discount = 0;
        foreach ((array) ($order->bill_snapshot['lines'] ?? []) as $billLine) {
            if (is_array($billLine) && ($billLine['code'] ?? null) === 'coupon') {
                $discount += abs((int) ($billLine['amount'] ?? 0));
            }
        }

        $lines = [];
        foreach ($unitsByItem as $itemId => $units) {
            $units = (int) $units;
            if ($units === 0) {
                continue;
            }
            /** @var CustomerOrderItem|null $item */
            $item = $order->items->firstWhere('id', (int) $itemId);
            if ($item === null) {
                throw new DomainException('That item is not on this order.');
            }
            $left = (int) $item->qty - ($already[$item->id] ?? 0);
            if ($units < 0 || $units > $left) {
                throw new DomainException("Only {$left} of ".($item->product_snapshot['name'] ?? 'this item').' can still be refunded.');
            }
            $sellerId = (int) ($sellerOf[$item->listing_id] ?? 0);
            if ($sellerId === 0) {
                throw new DomainException('The seller of an item could not be found.');
            }

            $value = (int) $item->unit_price * $units;
            $couponShare = $itemsTotal > 0 ? (int) round($discount * $value / $itemsTotal) : 0;
            $lines[] = [
                'order_item_id' => (int) $item->id,
                'seller_profile_id' => $sellerId,
                'qty' => $units,
                'item_value' => $value,
                'refund_amount' => max(0, $value - $couponShare),
            ];
        }

        if ($lines === []) {
            throw new DomainException('Choose at least one item to refund.');
        }

        return $lines;
    }
}
