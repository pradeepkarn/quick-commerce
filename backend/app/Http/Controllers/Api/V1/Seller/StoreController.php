<?php

namespace App\Http\Controllers\Api\V1\Seller;

use App\Http\Resources\Api\V1\SellerStoreResource;
use App\Models\Store;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class StoreController
{
    public function __invoke(): AnonymousResourceCollection
    {
        return SellerStoreResource::collection(Store::query()->whereNull('archived_at')->orderBy('name')->orderBy('id')->get());
    }
}
