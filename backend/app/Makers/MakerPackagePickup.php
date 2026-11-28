<?php

namespace App\Makers;

use App\Makers\Models\Maker;
use App\Makers\Models\MakerListing;
use App\Models\Listing;
use App\Orders\Contracts\PackagePickupInterface;
use App\Orders\Data\PackagePickup;
use App\Orders\Data\SellerPickupSnapshot;

/**
 * A5c (docs/prompts/artisan-makers.md): a product of a maker who ships from their own address goes in its own package,
 * collected by the courier from the maker's pickup address (A5b), with the maker as the courier's contact. The seller
 * still invoices it from its own registered address. Bound only while the makers module is on.
 */
class MakerPackagePickup implements PackagePickupInterface
{
    public function pickupFor(Listing $listing): ?PackagePickup
    {
        $link = MakerListing::with('maker')->where('listing_id', $listing->id)->whereNotNull('approved_at')->first();
        $maker = $link?->maker;
        if ($maker === null || ! self::shipsFromThem($maker)) {
            return null;
        }

        return new PackagePickup(
            key: 'maker-'.$maker->id,
            pickup: self::snapshotFor($maker),
            label: 'Ships from '.($maker->group_name ?: $maker->name).($maker->pickup_district ? ', '.$maker->pickup_district : ''),
        );
    }

    /** The maker is active, switched to ship from their own address, and has one saved. */
    public static function shipsFromThem(Maker $maker): bool
    {
        return $maker->status === Maker::ACTIVE && $maker->ships_from_own_address && $maker->hasPickupAddress();
    }

    /** The maker's pickup address as it goes on a package (its fingerprint identifies the courier warehouse). */
    public static function snapshotFor(Maker $maker): SellerPickupSnapshot
    {
        return new SellerPickupSnapshot(
            line1: (string) $maker->pickup_address,
            line2: $maker->pickup_landmark ?: null,
            city: collect([$maker->pickup_city, $maker->pickup_district])->filter()->unique()->implode(', '),
            state: (string) $maker->pickup_state,
            postalCode: (string) $maker->pickup_pincode,
            country: 'India',
            contactName: (string) $maker->pickup_name,
            contactPhone: (string) $maker->pickup_phone,
        );
    }
}
