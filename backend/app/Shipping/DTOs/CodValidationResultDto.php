<?php

namespace App\Shipping\DTOs;

final readonly class CodValidationResultDto
{
    /**
     * @param  list<string>  $failureReasons  every reason COD cannot be used (delivery problems included)
     * @param  list<string>  $deliveryReasons  packages that cannot be delivered at all, whatever the payment method
     */
    public function __construct(
        public bool $isAvailable,
        public array $failureReasons = [],
        public array $deliveryReasons = [],
    ) {}

    /**
     * Some package cannot be delivered to this pincode: no payment method helps.
     */
    public function deliveryBlocked(): bool
    {
        return $this->deliveryReasons !== [];
    }

    public function reasonMessage(): ?string
    {
        return empty($this->failureReasons) ? null : implode('; ', $this->failureReasons);
    }
}
