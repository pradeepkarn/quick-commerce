<?php

namespace App\Billing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Razorpay subscription made when a merchant chose a plan, waiting for the mandate to be approved in Checkout.
 *
 * @property string $id
 * @property int $merchant_id
 * @property int $plan_id
 * @property string $razorpay_subscription_id
 * @property string $razorpay_mode
 * @property Carbon|null $starts_at first charge, when later than now (end of the trial or of the paid month)
 * @property string $status created, authenticated
 * @property Carbon|null $authenticated_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Plan $plan
 */
class SubscriptionCheckout extends Model
{
    use HasUlids;

    public const CREATED = 'created';

    public const AUTHENTICATED = 'authenticated';

    /** @var list<string> */
    protected $fillable = ['merchant_id', 'plan_id', 'razorpay_subscription_id', 'razorpay_mode', 'starts_at', 'status', 'authenticated_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'authenticated_at' => 'datetime'];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
