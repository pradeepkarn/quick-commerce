<?php

namespace App\Orders\DTOs;

use DateTimeInterface;

final readonly class SellerOrderStatusDto
{
    public function __construct(
        public string $sellerOrderId,
        public int $sellerProfileId,
        public string $status,
        public ?string $orderId = null,
        public ?DateTimeInterface $deliveredAt = null,
        public ?DateTimeInterface $cancelledAt = null,
        public ?DateTimeInterface $placedAt = null,
        /** The delivery charge the seller is owed (paise): what the customer paid, less any given back */
        public int $deliveryFeePaise = 0,
        /** GST rate inside that charge (the principal item's) */
        public float $deliveryGstRate = 0.0,
    ) {}
}
