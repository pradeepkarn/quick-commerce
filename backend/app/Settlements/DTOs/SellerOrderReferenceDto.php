<?php

namespace App\Settlements\DTOs;

use Carbon\CarbonInterface;

/**
 * What Settlements' exports show about a seller order, read through SellerOrderReferenceLookupInterface.
 */
final readonly class SellerOrderReferenceDto
{
    public function __construct(
        public string $sellerOrderId,
        public string $orderNumber,
        public ?string $invoiceNumber,
        public ?CarbonInterface $placedAt,
        public ?CarbonInterface $deliveredAt,
    ) {}
}
