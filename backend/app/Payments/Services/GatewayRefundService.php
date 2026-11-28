<?php

namespace App\Payments\Services;

use App\Payments\Contracts\GatewayRefundInterface;
use App\Payments\Contracts\OnlinePaymentGatewayInterface;
use App\Payments\DTOs\GatewayRefundDto;
use App\Payments\Enums\PaymentAttemptStatus;
use App\Payments\Models\Payment;
use DomainException;
use Illuminate\Support\Facades\Log;
use Throwable;

class GatewayRefundService implements GatewayRefundInterface
{
    public function __construct(private readonly PaymentGatewayManager $gateways) {}

    public function refundToOriginalMethod(string $orderId, int $amountPaise, string $reference): ?GatewayRefundDto
    {
        if ($amountPaise <= 0) {
            return null;
        }

        [$payment, $gateway] = $this->capturedPayment($orderId);
        if ($payment === null || $gateway === null || $payment->gateway_payment_id === null) {
            return null;
        }

        try {
            return $gateway->refund($payment->gateway_payment_id, $amountPaise, $reference, $payment->mode)->withGateway($payment->gateway);
        } catch (Throwable $e) {
            Log::warning("Gateway refund failed for order {$orderId} ({$reference}): {$e->getMessage()}");

            return null;
        }
    }

    public function refundStatus(string $orderId, string $gatewayRefundId): ?GatewayRefundDto
    {
        [$payment, $gateway] = $this->capturedPayment($orderId);
        if ($payment === null || $gateway === null) {
            return null;
        }

        try {
            return $gateway->fetchRefund($gatewayRefundId, $payment->mode)->withGateway($payment->gateway);
        } catch (Throwable $e) {
            Log::warning("Could not read gateway refund {$gatewayRefundId}: {$e->getMessage()}");

            return null;
        }
    }

    public function findOrderRefund(string $orderId, string $gatewayRefundId): GatewayRefundDto
    {
        [$payment, $gateway] = $this->capturedPayment($orderId);
        if ($payment === null || $gateway === null || $payment->gateway_payment_id === null) {
            throw new DomainException('This order has no captured online payment to check the refund against.');
        }
        $name = ucfirst($payment->gateway);

        try {
            $refund = $gateway->fetchRefund($gatewayRefundId, $payment->mode);
        } catch (Throwable $e) {
            Log::warning("Could not read gateway refund {$gatewayRefundId} for order {$orderId}: {$e->getMessage()}");

            throw new DomainException("{$name} could not find that refund ID. Copy it from the {$name} dashboard (Refunds) and try again.");
        }

        if ($refund->gatewayPaymentId !== $payment->gateway_payment_id) {
            throw new DomainException("That {$name} refund is for a different payment, not this order's.");
        }

        return $refund->withGateway($payment->gateway);
    }

    public function orderIdForPayment(string $gateway, string $gatewayPaymentId): ?string
    {
        $orderId = Payment::where('gateway', $gateway)
            ->where('gateway_payment_id', $gatewayPaymentId)
            ->where('status', PaymentAttemptStatus::Captured->value)
            ->value('order_id');

        return $orderId !== null ? (string) $orderId : null;
    }

    public function paymentIsHeld(string $orderId): bool
    {
        return Payment::where('order_id', $orderId)->get()->contains(fn (Payment $payment) => $payment->isHeld());
    }

    public function releaseHold(string $orderId): bool
    {
        return app(OnlinePaymentService::class)->releaseHold($orderId);
    }

    /**
     * @return array{0: Payment|null, 1: OnlinePaymentGatewayInterface|null}
     */
    private function capturedPayment(string $orderId): array
    {
        $payment = Payment::where('order_id', $orderId)
            ->where('status', PaymentAttemptStatus::Captured->value)
            ->whereNull('flag')
            ->first();

        if (! $payment || ! $this->gateways->has($payment->gateway)) {
            return [null, null];
        }

        $gateway = $this->gateways->get($payment->gateway);

        return $gateway instanceof OnlinePaymentGatewayInterface ? [$payment, $gateway] : [null, null];
    }
}
