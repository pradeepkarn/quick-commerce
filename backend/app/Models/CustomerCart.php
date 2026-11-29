<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $owner_key
 * @property string $store_id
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
        'version',
        'tip',
        'coupon_code',
        'address_id',
    ];

    /** @return HasMany<CustomerCartItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CustomerCartItem::class);
    }
}
