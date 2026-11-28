<?php

namespace App\Payments\Contracts;

use App\Payments\DTOs\GatewayRefundDto;

/**
 * Refunds back to the payment method an order was paid with. Used by customer refunds (returns, cancellations,
 * undelivered items) for online orders.
 */
interface GatewayRefundInterface
{
    /**
     * Send this amount back through the gateway that took the order's payment. Null when the order has no captured
     * online payment or the gateway refused or could not be reached; the caller then pays the customer by hand.
     */
    public function refundToOriginalMethod(string $orderId, int $amountPaise, string $reference): ?GatewayRefundDto;

    /**
     * The gateway's current state of a refund it made for this order; null when it cannot be read now.
     */
    public function refundStatus(string $orderId, string $gatewayRefundId): ?GatewayRefundDto;

    /**
     * A refund made outside the shop (in the gateway's dashboard), read from the gateway and checked to belong to this
     * order's payment (docs/prompts/order-alerts.md, R1).
     *
     * @throws \DomainException with a message for admin when it cannot be read or is for another payment
     */
    public function findOrderRefund(string $orderId, string $gatewayRefundId): GatewayRefundDto;

    /**
     * The order a captured gateway payment belongs to; null when the shop doesn't know the payment.
     */
    public function orderIdForPayment(string $gateway, string $gatewayPaymentId): ?string;

    /**
     * Hold, then capture (docs/prompts/hold-capture.md): the order's online payment is authorised but not captured yet,
     * so nothing can be refunded through the gateway (there is nothing to refund).
     */
    public function paymentIsHeld(string $orderId): bool;

    /**
     * Hold, then capture: nothing of the order will be captured (every package cancelled); the gateway gives the held
     * money back by itself. Returns false when the payment was not held.
     */
    public function releaseHold(string $orderId): bool;
}
