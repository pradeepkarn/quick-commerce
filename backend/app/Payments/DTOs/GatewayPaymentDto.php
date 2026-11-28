<?php

namespace App\Payments\DTOs;

use App\Payments\Enums\PaymentAttemptStatus;

readonly class GatewayPaymentDto
{
    public function __construct(
        public string $gatewayPaymentId,
        public ?string $gatewayOrderId,
        public PaymentAttemptStatus $status,
        public int $amountPaise,
        public string $currency = 'INR',
        public ?string $methodDetail = null,
        public ?string $failureReason = null,
        // The gateway's charge on a captured payment, GST included, and the GST part (paise); null until known
        public ?int $feePaise = null,
        public ?int $taxPaise = null,
    ) {}
}
