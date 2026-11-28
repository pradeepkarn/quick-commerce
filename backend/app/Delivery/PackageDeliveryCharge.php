<?php

namespace App\Delivery;

/** What the customer pays to have one package delivered, and how far it is from free delivery. */
final readonly class PackageDeliveryCharge
{
    public function __construct(
        public string $packageKey,
        public int $sellerProfileId,
        public int $chargePaise,
        public int $weightGrams,
        /** Worth enough (light items only) for free delivery */
        public bool $freeDelivery,
        /** Add this much more to this package for free delivery (null when already free or it would not help) */
        public ?int $addForFreePaise,
    ) {}
}
