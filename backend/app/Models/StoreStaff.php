<?php

namespace App\Models;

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
