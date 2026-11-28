<?php

namespace App\Sellers\Contracts;

use App\Sellers\DTOs\SellerTaxDetailsDto;

interface SellerTaxDetailsLookupInterface
{
    public function getSellerTaxDetails(int $sellerProfileId): ?SellerTaxDetailsDto;
}
