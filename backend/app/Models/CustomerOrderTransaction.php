<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A money movement on an app order: the online charge, cash due on delivery, or a refund.
 *
 * @property string $id
 * @property string $customer_order_id
 * @property string $type charge | cod_due | refund
 * @property string $gateway
 * @property string $status pending | captured | processed | failed
 * @property int $amount paise
 * @property string|null $gateway_order_id
 * @property string|null $gateway_payment_id
 * @property string|null $gateway_refund_id
 * @property array<string, mixed>|null $meta
 */
class CustomerOrderTransaction extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
        ];
    }

    /** @return BelongsTo<CustomerOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(CustomerOrder::class, 'customer_order_id');
    }
}
