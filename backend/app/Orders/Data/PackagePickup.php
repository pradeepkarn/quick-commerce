<?php

namespace App\Orders\Data;

/**
 * A product that ships from somewhere other than its seller's own pickup address, on the seller's behalf (for example a
 * partner shop). Products with the same key go in one package of that seller, collected
 * from this address; the seller still issues the invoice from its own registered address.
 */
final readonly class PackagePickup
{
    public function __construct(
        public string $key,
        public SellerPickupSnapshot $pickup,
        public string $label,
    ) {}
}
