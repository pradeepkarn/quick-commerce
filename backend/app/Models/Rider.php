<?php

namespace App\Models;

use App\Billing\Enums\PlanLimit;
use App\Billing\Services\PlanLimits;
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

    protected static function booted(): void
    {
        // Plan limit: a merchant's own rider who starts (or starts again) taking jobs
        static::saving(function (Rider $rider): void {
            if ($rider->merchant_id !== null && $rider->is_active && (! $rider->exists || $rider->isDirty(['is_active', 'merchant_id']))) {
                app(PlanLimits::class)->assertCanAdd((int) $rider->merchant_id, PlanLimit::Riders);
            }
        });
    }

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
