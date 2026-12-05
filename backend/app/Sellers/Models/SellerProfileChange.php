<?php

namespace App\Sellers\Models;

use App\Models\Admin;
use App\Models\SellerProfile;
use App\Models\User;
use App\Stores\Tenancy\BelongsToMerchant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One changed business detail of a seller (docs/prompts/seller-snapshot.md). PAN and bank values are stored masked.
 *
 * @property int $id
 * @property int $seller_profile_id
 * @property string $field
 * @property string|null $old_value
 * @property string|null $new_value
 * @property int|null $changed_by_user_id
 * @property int|null $allowed_by_admin_id
 * @property CarbonImmutable|null $created_at
 * @property-read SellerProfile $sellerProfile
 * @property-read User|null $changedBy
 * @property-read Admin|null $allowedBy
 */
class SellerProfileChange extends Model
{
    use BelongsToMerchant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'seller_profile_id',
        'field',
        'old_value',
        'new_value',
        'changed_by_user_id',
        'allowed_by_admin_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<SellerProfile, $this>
     */
    public function sellerProfile(): BelongsTo
    {
        return $this->belongsTo(SellerProfile::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function allowedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'allowed_by_admin_id');
    }
}
