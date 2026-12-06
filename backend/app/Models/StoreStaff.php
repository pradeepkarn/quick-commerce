<?php

namespace App\Models;

use App\Billing\Enums\PlanLimit;
use App\Billing\Services\PlanLimits;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Tenancy\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $store_id
 * @property int $user_id
 * @property StoreStaffRole $role
 */
class StoreStaff extends Model
{
    use BelongsToMerchant;

    protected $table = 'store_staff';

    protected $fillable = ['user_id', 'role'];

    protected static function booted(): void
    {
        // Plan limit: a new manager or picker (someone already on another of the merchant's stores doesn't count twice)
        static::creating(function (StoreStaff $member): void {
            if ($member->role !== StoreStaffRole::Owner) {
                $merchantId = Store::query()->withoutGlobalScopes()->whereKey($member->store_id)->value('merchant_id');
                if ($merchantId !== null) {
                    app(PlanLimits::class)->assertCanAdd((int) $merchantId, PlanLimit::Staff, userId: (int) $member->user_id);
                }
            }
        });
    }

    protected function casts(): array
    {
        return ['role' => StoreStaffRole::class];
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
