<?php

namespace App\Payments\DTOs;

use App\Payments\Enums\PaymentMode;

readonly class PaymentSettingsDto
{
    public function __construct(
        public bool $codEnabled = true,
        public ?int $codMaxOrderPaise = null,
        public bool $onlineEnabled = false,
        public ?string $onlineGateway = null,
        public PaymentMode $mode = PaymentMode::Test,
        public int $pendingExpiryMinutes = 30,
        // Cancellation fee after a free window (docs/prompts/cancellation-fee.md): off until the owner turns it on
        public bool $cancelFeeEnabled = false,
        public int $cancelFreeMinutes = 60,
        public float $cancelFeePercent = 2.0,
        public float $cancelFeeGstPercent = 18.0,
        // Hold, then capture (docs/prompts/hold-capture.md): off until the owner turns it on
        public bool $holdEnabled = false,
        public int $holdCaptureAfterHours = 72,
        public int $holdGatewayExpiryMinutes = 5760,
    ) {}
}
