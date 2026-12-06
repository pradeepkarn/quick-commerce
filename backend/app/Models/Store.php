<?php

namespace App\Models;

use App\Billing\Enums\PlanLimit;
use App\Billing\Services\PlanLimits;
use App\Enums\SellerStatus;
use App\Stores\Enums\DeliveryMode;
use App\Stores\Services\OpeningHours;
use App\Stores\Tenancy\BelongsToMerchant;
use Carbon\CarbonInterface;
use Database\Factories\StoreFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property int $merchant_id
 * @property string $name
 * @property array<string, list<array{opens_at: string, closes_at: string}>> $opening_hours
 * @property bool $is_open
 * @property CarbonInterface|null $archived_at
 * @property DeliveryMode $delivery_mode
 * @property int $delivery_radius_m
 * @property int $min_order_paise
 * @property int $delivery_fee_paise
 * @property int|null $free_delivery_from_paise
 * @property int $small_cart_fee_paise
 * @property int|null $small_cart_below_paise
 * @property int $handling_fee_paise
 * @property int $avg_prep_minutes
 */
class Store extends Model
{
    use BelongsToMerchant, HasUlids;

    /** @use HasFactory<StoreFactory> */
    use HasFactory;

    protected $fillable = [
        'name', 'address_line1', 'address_line2', 'city', 'state', 'postal_code',
        'lat', 'lng', 'delivery_radius_m', 'opening_hours', 'is_open', 'min_order_paise',
        'avg_prep_minutes', 'delivery_mode',
    ];

    protected static function booted(): void
    {
        // Plan limit: a new store, or one brought back from the archive, needs room in the merchant's plan
        static::saving(function (Store $store): void {
            if ($store->archived_at === null && (! $store->exists || $store->isDirty('archived_at'))) {
                app(PlanLimits::class)->assertCanAdd((int) $store->merchant_id, PlanLimit::Stores);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'opening_hours' => 'array',
            'is_open' => 'boolean',
            'archived_at' => 'immutable_datetime',
            'delivery_mode' => DeliveryMode::class,
            'lat' => 'decimal:6',
            'lng' => 'decimal:6',
        ];
    }

    /** @return BelongsTo<SellerProfile, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(SellerProfile::class, 'merchant_id');
    }

    /** @return HasMany<StoreStaff, $this> */
    public function staff(): HasMany
    {
        return $this->hasMany(StoreStaff::class);
    }

    public function isOpenAt(CarbonInterface $at): bool
    {
        return $this->is_open && $this->archived_at === null
            && $this->merchant?->status === SellerStatus::Approved
            && OpeningHours::contains($this->opening_hours, $at);
    }
}
