<?php

namespace App\Sellers\Services;

use App\Models\SellerProfile;
use App\Sellers\Contracts\SellerTaxDetailsLookupInterface;
use App\Sellers\DTOs\SellerTaxDetailsDto;

class SellerTaxDetailsLookupService implements SellerTaxDetailsLookupInterface
{
    public function getSellerTaxDetails(int $sellerProfileId): ?SellerTaxDetailsDto
    {
        /** @var SellerProfile|null $profile */
        $profile = SellerProfile::find($sellerProfileId);
        if ($profile === null) {
            return null;
        }

        $address = collect([$profile->pickup_address_line1, $profile->pickup_address_line2, $profile->pickup_city, $profile->pickup_state, $profile->pickup_postal_code])
            ->filter()->implode(', ');

        return new SellerTaxDetailsDto(
            sellerProfileId: (int) $profile->id,
            legalName: (string) ($profile->legal_name ?: $profile->store_name),
            gstin: $profile->gstin ?: null,
            address: $address,
            state: (string) $profile->pickup_state,
        );
    }
}
