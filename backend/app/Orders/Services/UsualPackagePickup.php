<?php

namespace App\Orders\Services;

use App\Models\Listing;
use App\Orders\Contracts\PackagePickupInterface;
use App\Orders\Data\PackagePickup;

/** Every product ships from its seller's own pickup address (the default, and while the makers module is off). */
class UsualPackagePickup implements PackagePickupInterface
{
    public function pickupFor(Listing $listing): ?PackagePickup
    {
        return null;
    }
}
