<?php

namespace App\Sellers\DTOs;

/**
 * A seller as the recipient on Khilauna's GST tax invoice for its fees (docs/prompts/fee-invoices.md).
 */
final readonly class SellerTaxDetailsDto
{
    public function __construct(
        public int $sellerProfileId,
        public string $legalName,
        public ?string $gstin,
        public string $address,
        public string $state,
    ) {}
}
