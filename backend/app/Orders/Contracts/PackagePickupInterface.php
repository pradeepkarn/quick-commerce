<?php

namespace App\Orders\Contracts;

use App\Models\Listing;
use App\Orders\Data\PackagePickup;

/**
 * Where a listing ships from when it is not its seller's own pickup address (for example a partner shop). Null = as usual.
 */
interface PackagePickupInterface
{
    public function pickupFor(Listing $listing): ?PackagePickup;
}
