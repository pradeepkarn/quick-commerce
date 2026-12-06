<?php

namespace App\Billing\Models;

use App\Billing\Enums\PlanLimit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A merchant plan, edited in admin. Prices are before GST, in paise. A null limit means unlimited.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property int $monthly_price_paise
 * @property int|null $commission_bps
 * @property int|null $max_stores
 * @property int|null $max_listings_per_store
 * @property int|null $max_staff
 * @property int|null $max_riders
 * @property bool $is_public
 * @property bool $is_active
 * @property int $sort_order
 * @property string|null $razorpay_plan_id_test
 * @property string|null $razorpay_plan_id_live
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Plan extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'code', 'name', 'description', 'monthly_price_paise', 'commission_bps',
        'max_stores', 'max_listings_per_store', 'max_staff', 'max_riders',
        'is_public', 'is_active', 'sort_order',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'monthly_price_paise' => 'integer',
            'commission_bps' => 'integer',
            'max_stores' => 'integer',
            'max_listings_per_store' => 'integer',
            'max_staff' => 'integer',
            'max_riders' => 'integer',
            'is_public' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function limit(PlanLimit $limit): ?int
    {
        $value = $this->getAttribute($limit->value);

        return $value === null ? null : (int) $value;
    }

    /**
     * What a subscription keeps, so later edits to the plan don't change current subscribers silently.
     *
     * @return array{code: string, name: string, monthly_price_paise: int, commission_bps: int|null, max_stores: int|null, max_listings_per_store: int|null, max_staff: int|null, max_riders: int|null}
     */
    public function snapshot(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'monthly_price_paise' => $this->monthly_price_paise,
            'commission_bps' => $this->commission_bps,
            'max_stores' => $this->max_stores,
            'max_listings_per_store' => $this->max_listings_per_store,
            'max_staff' => $this->max_staff,
            'max_riders' => $this->max_riders,
        ];
    }
}
