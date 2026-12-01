<?php

namespace App\Payments\Services;

use App\Orders\Contracts\CustomerRefundServiceInterface;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Models\Order;
use App\Orders\Services\OrderService;
use App\Payments\Contracts\OnlinePaymentGatewayInterface;
use App\Payments\DTOs\GatewayPaymentDto;
use App\Payments\Enums\PaymentAttemptStatus;
use App\Payments\Models\Payment;
use App\Payments\Models\PaymentWebhook;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Online payment for orders: start a payment, read the browser's return and the gateway's webhooks, confirm the order
 * once (whichever arrives first), and cancel orders left unpaid.
 */
class OnlinePaymentService
{
    public const FLAG_LATE_CAPTURE = 'late_capture';

    public const FLAG_DUPLICATE_CAPTURE = 'duplicate_capture';

    public const FLAG_AMOUNT_MISMATCH = 'amount_mismatch';

    public const FLAG_REFUND_FAILED = 'refund_failed';

    /** Hold, then capture: the gateway gave a held payment back before it was captured */
    public const FLAG_HOLD_EXPIRED = 'hold_expired';

    /** Hold, then capture: capturing a held payment keeps failing */
    public const FLAG_CAPTURE_FAILED = 'capture_failed';

    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly PaymentSettingsService $settings,
        private readonly OrderService $orders,
    ) {}

    /**
     * When an unpaid order is cancelled.
     */
    public function expiresAt(Order $order): Carbon
    {
        $placedAt = $order->placed_at ?? $order->created_at ?? now();

        return Carbon::parse($placedAt)->addMinutes($this->settings->get()->pendingExpiryMinutes);
    }

    /**
     * Get the order ready to pay: the gateway order (reused across retries) and the options for its checkout script.
     *
     * @return array{script: string, options: array<string, mixed>}
     *
     * @throws DomainException when the order cannot be paid
     */
    public function start(Order $order): array
    {
        $this->expireIfDue($order);
        $order->refresh();

        if ($order->payment_method !== PaymentMethod::Online || $order->status !== OrderStatus::PendingPayment) {
            throw new DomainException('This order is not waiting for payment.');
        }

        $settings = $this->settings->get();
        $existing = Payment::where('order_id', $order->id)->latest()->first();

        if ($existing && in_array($existing->status, [PaymentAttemptStatus::Created, PaymentAttemptStatus::Failed], true)
            && $existing->amount_paise === (int) $order->grand_total) {
            $payment = $existing;
        } else {
            if (! $settings->onlineEnabled || $settings->onlineGateway === null) {
                throw new DomainException('Online payment is switched off right now. Please try again later or contact support.');
            }

            $gateway = $this->onlineGateway($settings->onlineGateway);
            if (! $gateway->isConfigured($settings->mode)) {
                throw new DomainException('Online payment is not available right now. Please try again later or contact support.');
            }

            try {
                // Hold, then capture (docs/prompts/hold-capture.md): the payment waits, authorised, until the order is packed
                $holdMinutes = $settings->holdEnabled ? $settings->holdGatewayExpiryMinutes : null;
                $gatewayOrder = $gateway->createOrder($order->order_number, ['order_id' => (string) $order->id, 'order_number' => $order->order_number], (int) $order->grand_total, $settings->mode, $holdMinutes);
            } catch (Throwable $e) {
                Log::warning("Payment start failed for order {$order->order_number}: {$e->getMessage()}");

                throw new DomainException('We could not reach the payment gateway. Please try again in a minute.');
            }

            $payment = Payment::create([
                'order_id' => $order->id,
                'gateway' => $gateway->code(),
                'mode' => $settings->mode,
                'gateway_order_id' => $gatewayOrder->gatewayOrderId,
                'amount_paise' => $gatewayOrder->amountPaise,
                'currency' => $gatewayOrder->currency,
                'status' => PaymentAttemptStatus::Created,
                'expires_at' => $this->expiresAt($order),
                'capture_mode' => $holdMinutes !== null ? Payment::CAPTURE_MANUAL : null,
            ]);
        }

        $gateway = $this->onlineGateway($payment->gateway);

        return [
            'script' => $gateway->checkoutScriptUrl(),
            'options' => $gateway->checkoutOptions($order, $payment->gateway_order_id, $payment->amount_paise, $payment->mode),
        ];
    }

    /**
     * The browser came back from the gateway's checkout. Returns true when the order is now paid.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws DomainException with a customer-facing message
     */
    public function handleReturn(Order $order, array $payload): bool
    {
        $payment = Payment::where('order_id', $order->id)
            ->where('gateway_order_id', (string) ($payload['razorpay_order_id'] ?? $payload['gateway_order_id'] ?? ''))
            ->first();

        if (! $payment) {
            throw new DomainException('We could not match this payment to your order. If money was taken, it will be refunded automatically.');
        }

        $gateway = $this->onlineGateway($payment->gateway);
        $gatewayPaymentId = $gateway->verifyReturn($payment->gateway_order_id, $payload, $payment->mode);
        if ($gatewayPaymentId === null) {
            throw new DomainException('We could not verify this payment. If money was taken, it will be confirmed or refunded automatically.');
        }

        try {
            $dto = $gateway->fetchPayment($gatewayPaymentId, $payment->mode);
        } catch (Throwable $e) {
            Log::warning("Payment check failed for order {$order->order_number}: {$e->getMessage()}");

            throw new DomainException('Your payment is being confirmed. This page will update once the payment gateway tells us.');
        }

        $this->process($payment, $dto);

        return $order->fresh()?->status === OrderStatus::Placed;
    }

    /**
     * A webhook from the gateway. Returns the HTTP status to answer with (4xx: rejected, 5xx: ask the gateway to retry).
     */
    public function handleWebhook(string $gatewayCode, Request $request): int
    {
        if (! $this->gateways->has($gatewayCode)) {
            return 404;
        }

        $gateway = $this->gateways->get($gatewayCode);
        if (! $gateway instanceof OnlinePaymentGatewayInterface) {
            return 404;
        }

        $event = $gateway->parseWebhook($request);
        if ($event === null) {
            return 400;
        }

        try {
            $webhook = PaymentWebhook::firstOrCreate(
                ['gateway' => $gatewayCode, 'event_id' => $event->eventId],
                ['event_type' => mb_substr($event->type, 0, 60), 'payment_id' => $event->payment?->gatewayPaymentId, 'payload' => $event->payload],
            );
        } catch (UniqueConstraintViolationException) {
            return 200; // the same event arriving twice at once
        }

        if ($webhook->processed_at !== null) {
            return 200;
        }

        if ($event->refund !== null) {
            try {
                // App orders first (customer_orders); otherwise the older web orders
                if (! app(AppOrderPaymentService::class)->applyGatewayRefund($gatewayCode, $event->refund)) {
                    app(CustomerRefundServiceInterface::class)->applyGatewayRefund($gatewayCode, $event->refund);
                }
            } catch (Throwable $e) {
                $webhook->update(['error' => mb_substr($e->getMessage(), 0, 500)]);
                report($e);

                return 500;
            }

            $webhook->update(['processed_at' => now(), 'error' => null]);

            return 200;
        }

        if ($event->payment === null) {
            $webhook->update(['processed_at' => now()]);

            return 200;
        }

        $gatewayPayment = $event->payment;
        $payment = Payment::where('gateway', $gatewayCode)
            ->where(function ($query) use ($gatewayPayment) {
                $query->where('gateway_order_id', (string) $gatewayPayment->gatewayOrderId)
                    ->orWhere('gateway_payment_id', $gatewayPayment->gatewayPaymentId);
            })
            ->first();

        if (! $payment) {
            try {
                $handled = app(AppOrderPaymentService::class)->applyGatewayPayment($gatewayCode, $gatewayPayment);
            } catch (Throwable $e) {
                $webhook->update(['error' => mb_substr($e->getMessage(), 0, 500)]);
                report($e);

                return 500;
            }
            $webhook->update(['processed_at' => now(), 'error' => $handled ? null : 'No payment for this gateway order']);

            return 200;
        }

        try {
            $this->process($payment, $gatewayPayment);
        } catch (Throwable $e) {
            $webhook->update(['error' => mb_substr($e->getMessage(), 0, 500)]);
            report($e);

            return 500;
        }

        $webhook->update(['processed_at' => now(), 'error' => null]);

        return 200;
    }

    /**
     * Saves the gateway's fee on a captured payment when it is known and not saved yet (docs/prompts/cancellation-fee.md).
     */
    public function recordFees(Payment $payment, GatewayPaymentDto $dto): void
    {
        if ($dto->feePaise === null || $dto->status !== PaymentAttemptStatus::Captured) {
            return;
        }

        Payment::whereKey($payment->id)
            ->where('gateway_payment_id', $dto->gatewayPaymentId)
            ->whereNull('gateway_fee_paise')
            ->update(['gateway_fee_paise' => $dto->feePaise, 'gateway_tax_paise' => $dto->taxPaise]);
    }

    /**
     * Apply the gateway's view of one payment: capture it if only authorised, record a failure, or confirm the order.
     * A capture that cannot be used (order already cancelled, a second capture) is refunded in full and flagged.
     */
    public function process(Payment $payment, GatewayPaymentDto $dto): void
    {
        $gateway = $this->onlineGateway($payment->gateway);

        if ($dto->status === PaymentAttemptStatus::Authorized) {
            if ($payment->capture_mode === Payment::CAPTURE_MANUAL) {
                $this->hold($payment, $dto);

                return;
            }
            $dto = $gateway->capture($dto->gatewayPaymentId, $dto->amountPaise, $payment->mode);
        }

        // The gateway gave a held payment back before we captured it (the hold ran out)
        if ($dto->status === PaymentAttemptStatus::Expired) {
            $this->holdExpired($payment, $dto);

            return;
        }

        if ($dto->status === PaymentAttemptStatus::Failed) {
            Payment::whereKey($payment->id)
                ->whereNot('status', PaymentAttemptStatus::Captured->value)
                ->whereNull('held_at')
                ->update(['status' => PaymentAttemptStatus::Failed->value, 'failure_reason' => $dto->failureReason, 'method_detail' => $dto->methodDetail]);

            return;
        }

        if ($dto->status !== PaymentAttemptStatus::Captured) {
            return;
        }

        $outcome = DB::transaction(function () use ($payment, $dto) {
            /** @var Payment $locked */
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === PaymentAttemptStatus::Captured) {
                return $locked->gateway_payment_id === $dto->gatewayPaymentId ? 'already' : 'duplicate';
            }

            // A held payment we (or the dashboard) captured: the order is already confirmed, so only mark it captured
            if ($locked->held_at !== null && $locked->status === PaymentAttemptStatus::Authorized && $locked->gateway_payment_id === $dto->gatewayPaymentId) {
                $locked->update(['status' => PaymentAttemptStatus::Captured, 'captured_at' => now(), 'capture_error' => null]);

                return 'held_captured';
            }

            $updates = [
                'status' => PaymentAttemptStatus::Captured,
                'gateway_payment_id' => $dto->gatewayPaymentId,
                'method_detail' => $dto->methodDetail,
                'captured_at' => now(),
                'failure_reason' => null,
            ];

            if ($dto->amountPaise !== $locked->amount_paise || $dto->currency !== $locked->currency) {
                $locked->update($updates + [
                    'flag' => self::FLAG_AMOUNT_MISMATCH,
                    'flag_note' => "Gateway reported {$dto->currency} {$dto->amountPaise} paise; order expects {$locked->currency} {$locked->amount_paise}.",
                ]);

                return 'mismatch';
            }

            $locked->update($updates);

            return 'captured';
        });

        // The gateway's fee on this payment (for the cancellation fee), whichever way the capture reached us
        $this->recordFees($payment, $dto);

        if ($outcome === 'held_captured') {
            // Refunds of packages cancelled while the money was held can go out now
            app(CustomerRefundServiceInterface::class)->sendWaitingRefunds($payment->order_id);

            return;
        }

        if ($outcome === 'already' || $outcome === 'mismatch') {
            if ($outcome === 'mismatch') {
                Log::error("Payment {$dto->gatewayPaymentId} amount does not match order {$payment->order_id}; not confirmed.");
            }

            return;
        }

        if ($outcome === 'duplicate') {
            $this->refundUnusable($payment->fresh() ?? $payment, $dto, self::FLAG_DUPLICATE_CAPTURE, 'Second payment for an order already paid');

            return;
        }

        if (! $this->orders->confirmPaidOrder($payment->order_id, $dto->gatewayPaymentId)) {
            $this->refundUnusable($payment->fresh() ?? $payment, $dto, self::FLAG_LATE_CAPTURE, 'Paid after the order was cancelled');
        }
    }

    /**
     * Admin "Check with gateway": read every payment on this gateway order and apply what has changed.
     *
     * @throws Throwable when the gateway cannot be reached
     */
    public function recheck(Payment $payment): Payment
    {
        $gateway = $this->onlineGateway($payment->gateway);

        foreach ($gateway->fetchOrderPayments($payment->gateway_order_id, $payment->mode) as $dto) {
            if (in_array($dto->status, [PaymentAttemptStatus::Captured, PaymentAttemptStatus::Authorized, PaymentAttemptStatus::Failed], true)) {
                $this->process($payment, $dto);
            }
        }

        return $payment->fresh() ?? $payment;
    }

    /**
     * Cancel this order if it is unpaid past its deadline. Asks the gateway first, in case a payment's webhook was missed.
     */
    public function expireIfDue(Order $order): bool
    {
        if ($order->status !== OrderStatus::PendingPayment || $this->expiresAt($order)->isFuture()) {
            return false;
        }

        foreach (Payment::where('order_id', $order->id)->whereNot('status', PaymentAttemptStatus::Captured->value)->get() as $payment) {
            try {
                $gateway = $this->onlineGateway($payment->gateway);
                foreach ($gateway->fetchOrderPayments($payment->gateway_order_id, $payment->mode) as $dto) {
                    if (in_array($dto->status, [PaymentAttemptStatus::Captured, PaymentAttemptStatus::Authorized], true)) {
                        $this->process($payment, $dto);
                    }
                }
            } catch (Throwable $e) {
                // Expire anyway: a payment that lands later is refunded automatically as a late capture
                Log::warning("Could not check payments for order {$order->order_number} before expiry: {$e->getMessage()}");
            }
        }

        if ($order->fresh()?->status !== OrderStatus::PendingPayment) {
            return false;
        }

        $expired = $this->orders->expireUnpaidOrder($order->id);
        if ($expired) {
            Payment::where('order_id', $order->id)
                ->whereIn('status', [PaymentAttemptStatus::Created->value, PaymentAttemptStatus::Failed->value])
                ->update(['status' => PaymentAttemptStatus::Expired->value]);
        }

        return $expired;
    }

    /**
     * Cancel every online order left unpaid past its deadline. Returns how many were cancelled.
     */
    public function expireDue(): int
    {
        $minutes = $this->settings->get()->pendingExpiryMinutes;
        $count = 0;

        Order::where('status', OrderStatus::PendingPayment->value)
            ->where('placed_at', '<=', now()->subMinutes($minutes))
            ->orderBy('placed_at')
            ->each(function (Order $order) use (&$count) {
                if ($this->expireIfDue($order)) {
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Hold, then capture: captures a held payment (the order was packed, or it reached capture_by). Records the
     * gateway's fee and sends refunds that waited. A failure is saved and retried by payments:capture-held; after it
     * has failed for a day the payment is flagged.
     */
    public function captureHeld(Payment $payment): bool
    {
        $payment->refresh();
        if (! $payment->isHeld() || $payment->gateway_payment_id === null) {
            return false;
        }

        try {
            $dto = $this->onlineGateway($payment->gateway)->capture($payment->gateway_payment_id, $payment->amount_paise, $payment->mode);
        } catch (Throwable $e) {
            $payment->update(['capture_error' => mb_substr($e->getMessage(), 0, 500)]);
            Log::warning("Capturing held payment {$payment->gateway_payment_id} failed: {$e->getMessage()}");
            // The gateway may have given it back already
            try {
                $fresh = $this->onlineGateway($payment->gateway)->fetchPayment($payment->gateway_payment_id, $payment->mode);
                if ($fresh->status === PaymentAttemptStatus::Expired) {
                    $this->holdExpired($payment, $fresh);
                } elseif ($fresh->status === PaymentAttemptStatus::Captured) {
                    $this->process($payment, $fresh);

                    return true;
                }
            } catch (Throwable) {
                // Checked again on the next run
            }
            if ($payment->held_at !== null && $payment->held_at->lt(now()->subDay()) && $payment->flag === null) {
                $payment->update(['flag' => self::FLAG_CAPTURE_FAILED, 'flag_note' => mb_substr('Capturing the held payment keeps failing: '.$e->getMessage(), 0, 500)]);
            }

            return false;
        }

        $this->process($payment, $dto);

        return $payment->fresh()?->status === PaymentAttemptStatus::Captured;
    }

    /**
     * Hold, then capture: every package of the order was cancelled before capture, so nothing will ever be captured;
     * the gateway gives the money back when the hold ends.
     */
    public function releaseHold(string $orderId): bool
    {
        return Payment::where('order_id', $orderId)
            ->where('capture_mode', Payment::CAPTURE_MANUAL)
            ->where('status', PaymentAttemptStatus::Authorized->value)
            ->whereNotNull('held_at')
            ->whereNull('hold_released_at')
            ->update(['hold_released_at' => now()]) > 0;
    }

    /**
     * Authorised on a held order: saved as held (not captured) and the order confirmed as paid. A second payment for an
     * order already paid is left to run out (it was never captured, so nothing is charged) and flagged.
     */
    private function hold(Payment $payment, GatewayPaymentDto $dto): void
    {
        $outcome = DB::transaction(function () use ($payment, $dto) {
            /** @var Payment $locked */
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === PaymentAttemptStatus::Captured || $locked->held_at !== null) {
                return $locked->gateway_payment_id === $dto->gatewayPaymentId ? 'already' : 'duplicate';
            }

            $updates = [
                'status' => PaymentAttemptStatus::Authorized,
                'gateway_payment_id' => $dto->gatewayPaymentId,
                'method_detail' => $dto->methodDetail,
                'held_at' => now(),
                'capture_by' => now()->addHours($this->settings->get()->holdCaptureAfterHours),
                'failure_reason' => null,
            ];

            if ($dto->amountPaise !== $locked->amount_paise || $dto->currency !== $locked->currency) {
                $locked->update($updates + [
                    'flag' => self::FLAG_AMOUNT_MISMATCH,
                    'flag_note' => "Gateway reported {$dto->currency} {$dto->amountPaise} paise; order expects {$locked->currency} {$locked->amount_paise}.",
                ]);

                return 'mismatch';
            }

            $locked->update($updates);

            return 'held';
        });

        if ($outcome === 'duplicate') {
            $payment->update(['flag' => self::FLAG_DUPLICATE_CAPTURE, 'flag_note' => "Second payment {$dto->gatewayPaymentId} authorised for an order already paid; not captured, the gateway gives it back."]);

            return;
        }
        if ($outcome !== 'held') {
            return;
        }

        if (! $this->orders->confirmPaidOrder($payment->order_id, $dto->gatewayPaymentId)) {
            // Paid after the order was cancelled: never captured, so it simply runs out
            Payment::whereKey($payment->id)->update([
                'hold_released_at' => now(),
                'flag' => self::FLAG_LATE_CAPTURE,
                'flag_note' => "Authorised after the order was cancelled: {$dto->gatewayPaymentId}; not captured, the gateway gives it back.",
            ]);
        }
    }

    /** The gateway gave a held payment back before it was captured: flagged for the owner (the order is no longer paid). */
    private function holdExpired(Payment $payment, GatewayPaymentDto $dto): void
    {
        $payment->refresh();
        if ($payment->held_at === null || $payment->status === PaymentAttemptStatus::Captured) {
            return;
        }
        $released = $payment->hold_released_at !== null;
        $payment->update([
            'status' => PaymentAttemptStatus::Expired,
            'hold_released_at' => $payment->hold_released_at ?? now(),
            'flag' => $released ? $payment->flag : self::FLAG_HOLD_EXPIRED,
            'flag_note' => $released ? $payment->flag_note : "The hold ran out before capture; {$dto->gatewayPaymentId} went back to the customer. The order is not paid: decide in admin.",
        ]);
    }

    private function refundUnusable(Payment $payment, GatewayPaymentDto $dto, string $flag, string $reason): void
    {
        $gateway = $this->onlineGateway($payment->gateway);
        $note = "{$reason}: {$dto->gatewayPaymentId}";

        try {
            $refund = $gateway->refund($dto->gatewayPaymentId, $dto->amountPaise, 'auto-'.$dto->gatewayPaymentId, $payment->mode);
            $payment->update(['flag' => $flag, 'flag_note' => "{$note}; refunded in full ({$refund->gatewayRefundId})", 'gateway_refund_id' => $refund->gatewayRefundId]);
        } catch (Throwable $e) {
            $payment->update(['flag' => self::FLAG_REFUND_FAILED, 'flag_note' => mb_substr("{$note}; automatic refund failed: {$e->getMessage()}", 0, 500)]);
            Log::error("Automatic refund failed for payment {$dto->gatewayPaymentId}: {$e->getMessage()}");
        }
    }

    private function onlineGateway(string $code): OnlinePaymentGatewayInterface
    {
        $gateway = $this->gateways->get($code);
        if (! $gateway instanceof OnlinePaymentGatewayInterface) {
            throw new DomainException("{$gateway->label()} does not take online payments.");
        }

        return $gateway;
    }
}
