<?php

namespace App\Delivery;

/** One cart line as delivery sees it: which package it goes in, what it is worth after coupon, and what it weighs. */
final readonly class DeliveryLine
{
    public function __construct(
        public int $listingId,
        public string $packageKey,
        public int $sellerProfileId,
        public int $valuePaise,
        public int $weightGrams,
        public bool $heavy,
    ) {}
}
