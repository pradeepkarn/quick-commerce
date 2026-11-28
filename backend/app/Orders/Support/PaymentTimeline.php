<?php

namespace App\Orders\Support;

use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Enums\RefundStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\CustomerRefund;
use App\Orders\Models\Order;
use App\Orders\Models\SellerOrder;
use Carbon\CarbonInterface;

/**
 * What happened to the customer's money on one order, in date order (docs/prompts/order-alerts.md, R2): paid, a
 * package cancelled, each refund started and where it stands. Words are for the customer ("you"); no payout details
 * beyond the last few characters of a reference.
 */
class PaymentTimeline
{
    public const TONE_DONE = 'done';

    public const TONE_WAITING = 'waiting';

    public const TONE_PROBLEM = 'problem';

    /**
     * @return list<array{at: CarbonInterface, title: string, detail: string|null, tone: string}>
     */
    public static function for(Order $order): array
    {
        $order->loadMissing(['sellerOrders.statusHistories']);
        $refunds = CustomerRefund::where('order_id', $order->id)->orderBy('created_at')->get();
        $multiple = $order->sellerOrders->count() > 1;
        $steps = [];

        $placedAt = $order->placed_at ?? $order->created_at;
        $total = self::money($order->grand_total);

        if ($order->payment_method === PaymentMethod::Online) {
            [$paidAt, $reference] = self::onlinePayment($order);
            if ($order->payment_status === PaymentStatus::Completed || $paidAt !== null) {
                $steps[] = self::step($paidAt ?? $placedAt, "Paid {$total} online", $reference !== null ? 'Payment reference ••••'.substr($reference, -6) : null, self::TONE_DONE);
            } elseif ($order->status === OrderStatus::Cancelled) {
                $steps[] = self::step($placedAt, 'Not paid', 'The online payment was not completed, so nothing was charged.', self::TONE_PROBLEM);
            } else {
                $steps[] = self::step($placedAt, "Waiting for your online payment of {$total}", null, self::TONE_WAITING);
            }
        } else {
            $steps[] = self::step($placedAt, "Pay {$total} in cash on delivery", null, self::TONE_WAITING);
            foreach ($order->sellerOrders as $package) {
                if ($package->delivered_at !== null && in_array($package->status, [SellerOrderStatus::Delivered, SellerOrderStatus::PartiallyDelivered, SellerOrderStatus::PartiallyRefunded, SellerOrderStatus::Refunded], true)) {
                    $steps[] = self::step($package->delivered_at, 'Paid '.self::money($package->expected_cod_amount_paise ?? $package->customerTotalPaise()).' in cash on delivery'.($multiple ? " ({$package->seller_store_name})" : ''), null, self::TONE_DONE);
                }
            }
        }

        foreach ($order->sellerOrders as $package) {
            if ($package->status === SellerOrderStatus::Cancelled && $package->cancelled_at !== null) {
                $by = match ($package->cancelled_by_type) {
                    'customer' => 'by you',
                    'seller' => 'by the seller',
                    'system' => 'because payment was not completed',
                    default => 'by us',
                };
                // Only the customer's own reason: a seller's or admin's note stays with them
                $reason = $package->cancelled_by_type === 'customer' ? $package->cancellation_reason : null;
                $steps[] = self::step($package->cancelled_at, ($multiple ? "Package from {$package->seller_store_name}" : 'Order').' cancelled '.$by, $reason, self::TONE_PROBLEM);
            }
        }

        foreach ($refunds as $refund) {
            array_push($steps, ...self::refundSteps($refund));
        }

        usort($steps, fn (array $a, array $b) => $a['at'] <=> $b['at']);

        return $steps;
    }

    /**
     * @return list<array{at: CarbonInterface, title: string, detail: string|null, tone: string}>
     */
    protected static function refundSteps(CustomerRefund $refund): array
    {
        $amount = self::money($refund->amount_paise);
        // Cancelled after the free window: the gateway charge was kept (docs/prompts/cancellation-fee.md)
        $kept = (int) $refund->cancellation_fee_paise;
        $steps = [self::step($refund->created_at, "Refund of {$amount} started", $kept > 0
            ? 'Paid '.self::money($refund->amount_paise + $kept).', payment gateway charge kept '.self::money($kept).' (cancelled after the free cancellation time).'
            : null, self::TONE_WAITING)];
        $toOriginal = $refund->payout_method === CustomerRefund::METHOD_ORIGINAL;

        $steps[] = match (true) {
            $refund->status === RefundStatus::Paid && $refund->payout_method === CustomerRefund::METHOD_HOLD_RELEASED => self::step(
                $refund->paid_at ?? $refund->updated_at,
                "Payment hold of {$amount} released",
                'You were never charged for it: your bank gives the held amount back when the hold ends, usually within a few days.',
                self::TONE_DONE,
            ),
            $refund->status === RefundStatus::Pending && $refund->gateway_status === 'awaiting_capture' => self::step(
                $refund->updated_at,
                'Refund will go out once your payment is confirmed',
                'Your payment is held until the rest of your order is packed; this part is refunded straight after.',
                self::TONE_WAITING,
            ),
            $refund->status === RefundStatus::Paid && $toOriginal => self::step(
                $refund->paid_at ?? $refund->updated_at,
                "Refunded {$amount} to your original payment method",
                'Reference ••••'.substr((string) $refund->gateway_refund_id, -6).'. Banks usually take 5–7 working days to show it in your account.',
                self::TONE_DONE,
            ),
            $refund->status === RefundStatus::Paid => self::step(
                $refund->paid_at ?? $refund->updated_at,
                "Refunded {$amount} to {$refund->payoutDestination()}",
                filled($refund->utr) ? 'Bank reference (UTR) ••••'.substr((string) $refund->utr, -4) : null,
                self::TONE_DONE,
            ),
            $refund->status === RefundStatus::Processing => self::step(
                $refund->updated_at,
                'Being refunded to your original payment method',
                'Banks usually take 5–7 working days after the refund is processed.',
                self::TONE_WAITING,
            ),
            $refund->status === RefundStatus::Failed => self::step(
                $refund->failed_at ?? $refund->updated_at,
                'Refund could not be paid',
                $refund->failure_reason,
                self::TONE_PROBLEM,
            ),
            $refund->status === RefundStatus::Pending && $refund->hasPayoutDetails() => self::step(
                $refund->updated_at,
                "We'll pay it to {$refund->payoutDestination()}",
                null,
                self::TONE_WAITING,
            ),
            $refund->status === RefundStatus::Pending => self::step(
                $refund->updated_at,
                'Waiting for your UPI or bank details',
                'Add them in the package section above so we can pay your refund.',
                self::TONE_WAITING,
            ),
            default => self::step($refund->updated_at, $refund->status->label(), null, self::TONE_WAITING),
        };

        return $steps;
    }

    /**
     * When the online payment came in and its reference, from the package history ("Paid online (pay_…)").
     *
     * @return array{0: CarbonInterface|null, 1: string|null}
     */
    protected static function onlinePayment(Order $order): array
    {
        /** @var SellerOrder $package */
        foreach ($order->sellerOrders as $package) {
            foreach ($package->statusHistories as $history) {
                if ($history->from_status === SellerOrderStatus::PendingPayment->value && $history->to_status === SellerOrderStatus::Placed->value) {
                    preg_match('/\b(pay_[A-Za-z0-9]+)\b/', (string) $history->reason, $m);

                    return [$history->created_at, $m[1] ?? null];
                }
            }
        }

        return [null, null];
    }

    /**
     * @return array{at: CarbonInterface, title: string, detail: string|null, tone: string}
     */
    protected static function step(?CarbonInterface $at, string $title, ?string $detail, string $tone): array
    {
        return ['at' => $at ?? now(), 'title' => $title, 'detail' => filled($detail) ? $detail : null, 'tone' => $tone];
    }

    protected static function money(int $paise): string
    {
        return '₹'.number_format($paise / 100, $paise % 100 === 0 ? 0 : 2);
    }
}
