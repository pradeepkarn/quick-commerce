<?php

namespace App\Billing\Models;

use App\Billing\Enums\BillingMethod;
use App\Billing\Enums\PlanLimit;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\SellerProfile;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A merchant's plan over time. The current row has no ended_at; limits come from plan_snapshot.
 *
 * @property string $id
 * @property int $merchant_id
 * @property int $plan_id
 * @property array{code: string, name: string, monthly_price_paise: int, commission_bps: int|null, max_stores: int|null, max_listings_per_store: int|null, max_staff: int|null, max_riders: int|null} $plan_snapshot
 * @property SubscriptionStatus $status
 * @property BillingMethod $billing
 * @property Carbon|null $trial_ends_at
 * @property Carbon|null $current_period_start
 * @property Carbon|null $current_period_end
 * @property Carbon|null $grace_ends_at
 * @property bool $cancel_at_period_end
 * @property string|null $razorpay_subscription_id
 * @property string|null $razorpay_mode
 * @property Carbon|null $ended_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Plan $plan
 * @property-read SellerProfile $merchant
 */
class MerchantSubscription extends Model
{
    use HasUlids;

    /** @var list<string> */
    protected $fillable = [
        'merchant_id', 'plan_id', 'plan_snapshot', 'status', 'billing', 'trial_ends_at', 'current_period_start',
        'current_period_end', 'grace_ends_at', 'cancel_at_period_end', 'razorpay_subscription_id', 'razorpay_mode', 'ended_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'plan_snapshot' => 'array',
            'status' => SubscriptionStatus::class,
            'billing' => BillingMethod::class,
            'trial_ends_at' => 'datetime',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'grace_ends_at' => 'datetime',
            'cancel_at_period_end' => 'boolean',
            'ended_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsTo<SellerProfile, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(SellerProfile::class, 'merchant_id');
    }

    /** @return HasMany<SubscriptionEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class);
    }

    public function limit(PlanLimit $limit): ?int
    {
        $value = $this->plan_snapshot[$limit->value] ?? null;

        return $value === null ? null : (int) $value;
    }

    public function planName(): string
    {
        return (string) ($this->plan_snapshot['name'] ?? 'Plan');
    }
}
