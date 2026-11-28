<?php

namespace App\Shared\DTOs;

/**
 * The courier and AWB of one shipment, as exports show it. Filled by Shipping for other modules' lookups.
 */
final readonly class ShipmentRefDto
{
    public function __construct(
        public string $shipmentId,
        public string $courier,
        public ?string $awb,
    ) {}
}
