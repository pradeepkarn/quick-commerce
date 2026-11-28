<?php

namespace App\Catalog\Services;

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\Product;
use App\Models\SellerProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A seller switching their own offers for a whole product off and on (out of stock for a while, away, rethinking
 * the price). Only this seller's offers change; the product, other sellers and orders already placed are untouched,
 * and resuming needs no new QC. Admin blocks work on the product and variants, so a seller cannot undo them here.
 */
class SellerListingPauseService
{
    /**
     * @return int how many offers were paused
     */
    public function pause(SellerProfile $seller, Product $product): int
    {
        return $this->switch($seller, $product, ListingStatus::Active, ListingStatus::Inactive);
    }

    /**
     * @return int how many offers were resumed
     */
    public function resume(SellerProfile $seller, Product $product): int
    {
        return $this->switch($seller, $product, ListingStatus::Inactive, ListingStatus::Active);
    }

    /**
     * Products where this seller has offers and every one of them is paused.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function wherePaused(Builder $query, int $sellerProfileId): Builder
    {
        return $query
            ->whereHas('listings', fn ($l) => $l->where('seller_profile_id', $sellerProfileId)->where('status', ListingStatus::Inactive))
            ->whereDoesntHave('listings', fn ($l) => $l->where('seller_profile_id', $sellerProfileId)->where('status', ListingStatus::Active));
    }

    protected function switch(SellerProfile $seller, Product $product, ListingStatus $from, ListingStatus $to): int
    {
        return DB::transaction(function () use ($seller, $product, $from, $to) {
            $listings = Listing::query()
                ->where('seller_profile_id', $seller->id)
                ->where('status', $from)
                ->whereIn('product_variant_id', $product->variants()->select('id'))
                ->lockForUpdate()
                ->get();

            // One by one, so each save refreshes the product's buy box and search data as an edit would
            $listings->each(fn (Listing $listing) => $listing->update([
                'status' => $to,
                // Pausing records when, so the product stays in the Google Shopping feed as out of stock for a while
                'paused_at' => $to === ListingStatus::Inactive ? now() : null,
            ]));

            return $listings->count();
        });
    }
}
