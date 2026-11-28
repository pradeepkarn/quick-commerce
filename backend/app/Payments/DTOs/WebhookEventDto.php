<?php

namespace App\Payments\DTOs;

readonly class WebhookEventDto
{
    /**
     * @param  string  $type  payment.captured, payment.failed, payment.authorized, order.paid, ...
     * @param  array<string, mixed>  $payload  as received, for the audit log
     */
    public function __construct(
        public string $eventId,
        public string $type,
        public ?GatewayPaymentDto $payment,
        public array $payload,
        public ?GatewayRefundDto $refund = null,
    ) {}
}
