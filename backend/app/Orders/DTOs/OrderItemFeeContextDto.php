<?php

namespace App\Orders\DTOs;

use DateTimeInterface;

final readonly class OrderItemFeeContextDto
{
    public function __construct(
        public int $orderItemId,
        public string $sellerOrderId,
        public string $orderId,
        public int $sellerProfileId,
        public int $unitPricePaise,
        public int $qty,
        public float $gstRate,
        public ?int $verticalId,
        public ?float $weightKg,
        public ?string $sellerPickupState,
        public ?string $sellerPickupPincode,
        public ?string $deliveryState,
        public ?string $deliveryPincode,
        public string $paymentMethod,
        public bool $sellerHasPan,
        public DateTimeInterface $placedAt,
        /** Settlement pricing: the shipping inside each unit's price, Khilauna's. unitPricePaise is then the seller's part */
        public int $unitLogisticsPaise = 0,
    ) {}

    /** Settlement pricing: Khilauna pays the courier from the price, so the seller is charged no shipping fee */
    public function sellerPaysShipping(): bool
    {
        return $this->unitLogisticsPaise <= 0;
    }

    public function lineTotalPaise(): int
    {
        return $this->unitPricePaise * $this->qty;
    }

    public function weightGrams(): ?int
    {
        if ($this->weightKg === null) {
            return null;
        }

        return (int) round($this->weightKg * 1000);
    }
}
