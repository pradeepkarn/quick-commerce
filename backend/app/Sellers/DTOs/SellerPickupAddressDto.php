<?php

namespace App\Sellers\DTOs;

use App\Sellers\Support\PickupAddressFingerprint;

final readonly class SellerPickupAddressDto
{
    /**
     * @param  string|null  $alias  the courier warehouse name to register this address under (null: WH-{seller id})
     */
    public function __construct(
        public int $sellerProfileId,
        public string $storeName,
        public string $phone,
        public ?string $email,
        public string $addressLine1,
        public ?string $addressLine2,
        public string $city,
        public string $state,
        public string $postalCode,
        public string $country,
        public ?string $gstin,
        public ?string $alias = null,
    ) {}

    public function fingerprint(): string
    {
        return PickupAddressFingerprint::of($this->addressLine1, $this->addressLine2, $this->city, $this->state, $this->postalCode, $this->country);
    }

    public function withAlias(string $alias): self
    {
        return new self(
            $this->sellerProfileId, $this->storeName, $this->phone, $this->email, $this->addressLine1, $this->addressLine2,
            $this->city, $this->state, $this->postalCode, $this->country, $this->gstin, $alias,
        );
    }
}
