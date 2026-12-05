<?php

namespace App\Models;

use App\Stores\Tenancy\MerchantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $owner_key
 * @property string $store_id
 * @property int $merchant_id
 * @property Store $store
 * @property int $version
 * @property int $tip
 * @property string|null $coupon_code
 * @property int|null $address_id
 */
class CustomerCart extends Model
{
    protected $fillable = [
        'owner_key',
        'store_id',
        'merchant_id',
        'version',
        'tip',
        'coupon_code',
        'address_id',
    ];

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withoutGlobalScope(MerchantScope::class);
    }

    /** @return HasMany<CustomerCartItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CustomerCartItem::class);
    }
}
