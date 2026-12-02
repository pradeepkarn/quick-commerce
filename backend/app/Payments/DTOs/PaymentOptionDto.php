<?php

namespace App\Payments\DTOs;

use App\Payments\Enums\PaymentMethod;

readonly class PaymentOptionDto
{
    public function __construct(
        public PaymentMethod $method,
        public string $gateway,
        public string $label,
        public bool $available,
        public ?string $reason = null,
    ) {}
}
