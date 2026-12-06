<?php

namespace App\Settlements\Services;

use App\Fees\Contracts\FeeCalculatorInterface;
use App\Fees\DTOs\FeeBreakdownDto;
use App\Fees\DTOs\FeeQuoteInput;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use App\Models\Product;
use App\Sellers\Contracts\SellerPayoutLookupInterface;
use App\Settlements\Contracts\SellerLedgerServiceInterface;
use App\Settlements\Enums\SettlementStatus;
use App\Settlements\Events\SettlementCreated;
use App\Settlements\Models\SellerOrderSettlement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What each seller is owed for a delivered app order (customer_orders).
 *
 * The seller is paid for the goods only: each item's price less the marketplace fees from Admin → Fees (commission,
 * closing and collection fees, GST on them) and the tax collected at source (TCS, TDS). The delivery, small-cart and
 * handling fees and the rider tip are not the seller's (sprynt-memory.md, "Customer fees"); coupons are paid by the
 * platform, so they don't reduce the seller's sale either.
 *
 * Each seller on the order gets one settlement, keyed "app:{order id}:{seller id}" in seller_order_id, held for
 * settlements.app_hold_days after delivery and then released and paid out with the weekly payouts like any other.
 */
class AppOrderSettlementService
{
    public function __construct(
        private readonly FeeCalculatorInterface $fees,
        private readonly SellerLedgerServiceInterface $ledger,
        private readonly SellerPayoutLookupInterface $sellers,
    ) {}

    public static function settlementKey(string $orderId, int $sellerProfileId): string
    {
        return "app:{$orderId}:{$sellerProfileId}";
    }

    /**
     * @return list<SellerOrderSettlement> one per seller on the order (existing ones are returned as they are)
     */
    public function settleDelivered(CustomerOrder $order): array
    {
        if ($order->status !== 'delivered') {
            return [];
        }

        $sellerId = $order->merchant_id;
        $key = self::settlementKey($order->id, $sellerId);

        return DB::transaction(function () use ($order, $key, $sellerId) {
            CustomerOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $existing = SellerOrderSettlement::forSellerOrder($key)->first();
            if ($existing !== null) {
                return [$existing];
            }

            $order->loadMissing('items');
            if ($order->items->isEmpty()) {
                return [];
            }
            $products = Product::query()->with('vertical')->whereIn('id', $order->items->pluck('product_id'))->get()->keyBy('id');
            $deliveredAt = CarbonImmutable::instance($order->delivered_at ?? now());

            // TDS is higher for a seller without a PAN (Sellers module, not the seller's row)
            $hasPan = filled($this->sellers->getSellerPayoutDetails($sellerId)?->pan);
            $snapshots = [];
            foreach ($order->items as $item) {
                /** @var CustomerOrderItem $item */
                $product = $products->get($item->product_id);
                $snapshots[] = $this->forItem($this->fees->quoteWithoutShipping(new FeeQuoteInput(
                    pricePaise: (int) $item->unit_price,
                    productGstRate: (float) ($product->vertical->gst_rate ?? 0),
                    verticalId: $product?->vertical_id,
                    paymentMethod: $order->payment_method === 'cod' ? 'cash_on_delivery' : 'online',
                    sellerHasPan: $hasPan,
                    effectiveDate: $order->created_at,
                    qty: (int) $item->qty,
                    merchantId: (int) $sellerId,
                )), (int) $item->id);
            }

            $holdDays = max(0, (int) config('settlements.app_hold_days', 1));
            $settlement = SellerOrderSettlement::create([
                'seller_order_id' => $key,
                'order_id' => (string) $order->id,
                'seller_profile_id' => $sellerId,
                'gross_amount' => array_sum(array_map(fn (FeeBreakdownDto $s) => $s->lineTotal->getPaise(), $snapshots)),
                'total_deductions' => array_sum(array_map(fn (FeeBreakdownDto $s) => $s->totalDeductions->getPaise(), $snapshots)),
                'net_payout' => array_sum(array_map(fn (FeeBreakdownDto $s) => $s->netPayout->getPaise(), $snapshots)),
                'claimable_credits' => array_sum(array_map(fn (FeeBreakdownDto $s) => $s->claimableCredits->getPaise(), $snapshots)),
                'status' => SettlementStatus::OnHold,
                'return_window_days' => $holdDays,
                'hold_until' => $deliveredAt->setTimezone((string) config('app.timezone'))->addDays($holdDays),
            ]);
            $this->ledger->recordEntriesForSettlement($settlement, $snapshots);

            DB::afterCommit(fn () => SettlementCreated::dispatch($settlement->id, $settlement->seller_order_id, $settlement->seller_profile_id, $settlement->net_payout));

            return [$settlement];
        });
    }

    /** The same breakdown, tagged with the app order item it is for (the ledger keys its entries by it). */
    private function forItem(FeeBreakdownDto $fees, int $itemId): FeeBreakdownDto
    {
        return new FeeBreakdownDto(
            sellingPrice: $fees->sellingPrice,
            qty: $fees->qty,
            lineTotal: $fees->lineTotal,
            taxableValue: $fees->taxableValue,
            commission: $fees->commission,
            closingFee: $fees->closingFee,
            shippingFee: $fees->shippingFee,
            collectionFee: $fees->collectionFee,
            totalMarketplaceFees: $fees->totalMarketplaceFees,
            gstOnFees: $fees->gstOnFees,
            tcs: $fees->tcs,
            tds: $fees->tds,
            totalDeductions: $fees->totalDeductions,
            netPayout: $fees->netPayout,
            claimableCredits: $fees->claimableCredits,
            zone: $fees->zone,
            scheduleId: $fees->scheduleId,
            scheduleVersion: $fees->scheduleVersion,
            commissionRateBps: $fees->commissionRateBps,
            gstRateOnFees: $fees->gstRateOnFees,
            tcsRate: $fees->tcsRate,
            tdsRate: $fees->tdsRate,
            orderItemId: $itemId,
        );
    }
}
