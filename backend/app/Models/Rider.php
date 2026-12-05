<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $merchant_id Null: a platform-pool rider
 * @property bool $is_active
 * @property bool $is_online
 */
class Rider extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_online' => 'boolean',
            'is_active' => 'boolean',
            'current_lat' => 'float',
            'current_lng' => 'float',
            'location_updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<SellerProfile, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(SellerProfile::class, 'merchant_id');
    }

    public function isPlatform(): bool
    {
        return $this->merchant_id === null;
    }

    /** @return HasMany<CustomerOrderDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(CustomerOrderDelivery::class);
    }
}
