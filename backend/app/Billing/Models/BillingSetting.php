<?php

namespace App\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Single-row billing settings, edited in admin.
 *
 * @property int $id
 * @property bool $auto_trial start a free trial when a merchant's KYC is approved
 * @property int|null $trial_plan_id whose limits apply during the trial
 * @property int $trial_days
 * @property int $grace_days full access kept after a failed payment or the trial's end, before selling pauses
 * @property-read Plan|null $trialPlan
 */
class BillingSetting extends Model
{
    /** @var list<string> */
    protected $fillable = ['auto_trial', 'trial_plan_id', 'trial_days', 'grace_days'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'auto_trial' => 'boolean',
            'trial_plan_id' => 'integer',
            'trial_days' => 'integer',
            'grace_days' => 'integer',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function trialPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'trial_plan_id');
    }

    public static function current(): self
    {
        return self::query()->first() ?? self::query()->create([
            'auto_trial' => true,
            'trial_plan_id' => Plan::query()->where('is_active', true)->orderBy('sort_order')->value('id'),
            'trial_days' => 30,
            'grace_days' => 7,
        ]);
    }
}
