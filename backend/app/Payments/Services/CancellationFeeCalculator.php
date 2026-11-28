<?php

namespace App\Payments\Services;

use App\Orders\Contracts\CancellationFeeLookupInterface;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Orders\Services\UnitRefundCalculator;
use App\Payments\DTOs\CancellationFeeDto;
use App\Payments\Enums\PaymentAttemptStatus;
use App\Payments\Models\Payment;
use Carbon\CarbonInterface;

/**
 * The cancellation fee after a free window (docs/prompts/cancellation-fee.md, C1). For a customer cancelling a package
 * they paid online, after the free window and with the switch on: the gateway's charge on the payment (as reported,
 * GST included; or the fallback percents), shared by the package's part of the payment. Everything else is free.
 * Only works the figures out; cancelling uses them (C2).
 */
class CancellationFeeCalculator implements CancellationFeeLookupInterface
{
    /** The content page with the Cancellation & Refund policy (Admin → Content → Pages) */
    public const POLICY_SLUG = 'return-policy';

    public function __construct(private readonly PaymentSettingsService $settings) {}

    public function forSellerOrder(SellerOrder $sellerOrder, ?CarbonInterface $now = null): CancellationFeeDto
    {
        $now ??= now();
        $settings = $this->settings->get();
        $sellerOrder->loadMissing('order', 'items');
        $order = $sellerOrder->order;
        $paid = $this->paidFor($sellerOrder);

        $payment = $order->payment_method === PaymentMethod::Online && $order->payment_status === PaymentStatus::Completed
            ? Payment::where('order_id', $order->id)
                ->where(fn ($q) => $q->where('status', PaymentAttemptStatus::Captured->value)->orWhere(fn ($h) => $h->where('status', PaymentAttemptStatus::Authorized->value)->whereNotNull('held_at')))
                ->latest('created_at')->first()
            : null;
        $paidAt = $payment?->paidAt();

        if ($payment === null || $paidAt === null) {
            return new CancellationFeeDto(false, $settings->cancelFeeEnabled, null, 0, 0, false, $paid, $paid);
        }

        // Held, not captured (docs/prompts/hold-capture.md): nothing was charged, so nothing is kept
        if ($payment->isHeld()) {
            return new CancellationFeeDto(true, $settings->cancelFeeEnabled, null, 0, 0, false, $paid, $paid);
        }

        // The free window counts from when the customer paid (authorised, for a payment that was held first)
        $freeUntil = $paidAt->toImmutable()->addMinutes($settings->cancelFreeMinutes);
        $reported = $payment->gateway_fee_paise !== null;
        $wholeFee = $reported
            ? (int) $payment->gateway_fee_paise
            : (int) round($payment->amount_paise * $settings->cancelFeePercent / 100 * (1 + $settings->cancelFeeGstPercent / 100));

        // This package's part of the payment pays its part of the charge; never more than was paid for it
        $share = $payment->amount_paise > 0 ? (int) round($wholeFee * $paid / $payment->amount_paise) : 0;
        $share = max(0, min($share, $paid));

        $charged = $settings->cancelFeeEnabled && ! $now->lessThan($freeUntil) && $paid - $share >= 1;
        $fee = $charged ? $share : 0;

        return new CancellationFeeDto(true, $settings->cancelFeeEnabled, $freeUntil, $fee, $share, $reported, $paid, $paid - $fee);
    }

    /**
     * The rule in one sentence for customers (checkout, order page, email); null while the fee is switched off.
     * "Free cancellation for 60 minutes after paying. After that, until your order is packed, the payment gateway
     * charge (about 2.4%) is kept if you cancel."
     */
    public function policyLine(): ?string
    {
        $settings = $this->settings->get();
        if (! $settings->cancelFeeEnabled) {
            return null;
        }
        $percent = round($settings->cancelFeePercent * (1 + $settings->cancelFeeGstPercent / 100), 1);

        return 'Free cancellation for '.self::window($settings->cancelFreeMinutes).' after paying. After that, until your order is packed, '
            .'the payment gateway charge (about '.rtrim(rtrim(number_format($percent, 1), '0'), '.').'%) is kept if you cancel.';
    }

    public function policyUrl(): string
    {
        return route('content.page', self::POLICY_SLUG);
    }

    /** 60 → "60 minutes", 120 → "2 hours", 1440 → "1 day" */
    public static function window(int $minutes): string
    {
        return match (true) {
            $minutes > 0 && $minutes % 1440 === 0 => ($minutes / 1440).' '.($minutes === 1440 ? 'day' : 'days'),
            $minutes > 0 && $minutes % 60 === 0 => ($minutes / 60).' '.($minutes === 60 ? 'hour' : 'hours'),
            default => $minutes.' '.($minutes === 1 ? 'minute' : 'minutes'),
        };
    }

    /** What the customer paid for the package's items, as a full cancellation refunds it (unit price less coupon). */
    protected function paidFor(SellerOrder $sellerOrder): int
    {
        return (int) $sellerOrder->items->sum(fn (OrderItem $item) => (int) $item->qty > 0
            ? UnitRefundCalculator::calculate((int) $item->unit_price, (int) $item->qty, (int) $item->coupon_discount_amount, 0, (int) $item->qty)->amountPaise
            : 0);
    }
}
