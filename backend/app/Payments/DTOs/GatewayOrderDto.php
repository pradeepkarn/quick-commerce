<?php

namespace App\Payments\DTOs;

readonly class GatewayOrderDto
{
    public function __construct(
        public string $gatewayOrderId,
        public int $amountPaise,
        public string $currency = 'INR',
    ) {}
}
