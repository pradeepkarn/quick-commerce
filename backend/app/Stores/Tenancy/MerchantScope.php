<?php

namespace App\Stores\Tenancy;

use App\Models\Listing;
use App\Models\ProductOffer;
use App\Models\Store;
use App\Models\StoreStaff;
use App\Pricing\Models\ListingPriceChange;
use App\Stores\Services\SellerStoreSelection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** @implements Scope<Model> */
final class MerchantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $request = request();
        $storeOwned = $model instanceof Store || $model instanceof StoreStaff;

        // Legacy tables still have platform callers using explicit owner, admin or system queries.
        if (! $storeOwned && ! MerchantContext::isSellerRequest($request)) {
            return;
        }

        $merchantId = MerchantContext::id($request);
        if ($merchantId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        if ($model instanceof StoreStaff) {
            $builder->whereExists(fn (QueryBuilder $stores) => $stores->selectRaw('1')->from('stores')
                ->whereColumn('stores.id', 'store_staff.store_id')->where('stores.merchant_id', $merchantId));

            return;
        }

        if ($model instanceof ListingPriceChange) {
            $storeId = app(SellerStoreSelection::class)->find($merchantId)?->id;
            $builder->whereExists(fn (QueryBuilder $listings) => $listings->selectRaw('1')->from('listings')
                ->whereColumn('listings.id', 'listing_price_changes.listing_id')->where('listings.seller_profile_id', $merchantId)
                ->where('listings.store_id', $storeId));

            return;
        }

        $column = match (true) {
            $model instanceof Store => 'merchant_id',
            $model instanceof ProductOffer => 'seller_id',
            default => 'seller_profile_id',
        };
        $builder->where($model->qualifyColumn($column), $merchantId);
        if ($model instanceof Listing) {
            $builder->where($model->qualifyColumn('store_id'), app(SellerStoreSelection::class)->find($merchantId)?->id);
        }
    }
}
