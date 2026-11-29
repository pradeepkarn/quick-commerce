<?php

namespace App\Orders\Contracts;

/**
 * The courier label of a package, only as it was saved when the courier was booked: never fetched from a courier.
 * For someone packing the parcel on the seller's behalf (for example a partner shop).
 */
interface PackageLabelLookupInterface
{
    public function hasSavedLabel(string $sellerOrderId): bool;

    /** The label PDF, or null when none was saved yet. */
    public function savedLabel(string $sellerOrderId): ?string;
}
