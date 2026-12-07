<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $customer_order_id
 * @property string $provider own_rider, shadowfax…
 * @property int|null $rider_id
 * @property string|null $external_tracking_id The partner's tracking id (Shadowfax)
 * @property string $status
 * @property int $rider_fee_paise
 * @property int $rider_tip_paise
 * @property int $cod_collected_paise
 * @property Carbon|null $assigned_at
 * @property Carbon|null $picked_up_at
 * @property Carbon|null $delivered_at
 * @property array<string, mixed>|null $meta What the partner sent: rider_name, rider_phone, lat, lng, location_at…
 */
class CustomerOrderDelivery extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'picked_up_at' => 'datetime',
            'delivered_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    /** @return BelongsTo<CustomerOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(CustomerOrder::class, 'customer_order_id');
    }

    /** @return BelongsTo<Rider, $this> */
    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class);
    }
}
