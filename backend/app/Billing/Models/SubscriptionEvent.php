<?php

namespace App\Billing\Models;

use App\Models\Admin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Append-only history of a merchant's billing: trials, plan changes, admin actions and (Phase 2) Razorpay events.
 *
 * @property int $id
 * @property int $merchant_id
 * @property string|null $merchant_subscription_id
 * @property string $type
 * @property string|null $from_status
 * @property string|null $to_status
 * @property int|null $admin_id
 * @property string|null $note
 * @property array<string, mixed>|null $data
 * @property Carbon|null $created_at
 * @property-read Admin|null $admin
 */
class SubscriptionEvent extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = ['merchant_id', 'merchant_subscription_id', 'type', 'from_status', 'to_status', 'admin_id', 'note', 'data'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    /** @return BelongsTo<Admin, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}
