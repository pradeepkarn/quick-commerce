<?php

namespace App\Stores\Tenancy;

trait BelongsToMerchant
{
    protected static function bootBelongsToMerchant(): void
    {
        static::addGlobalScope(new MerchantScope);
    }
}
