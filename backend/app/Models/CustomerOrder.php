<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An order placed in the customer app.
 *
 * @property string $id
 * @property string $order_number
 * @property int $user_id
 * @property string $store_id
 * @property int $merchant_id
 * @property array{name: string, location: array{lat: float, lng: float}, address: array<string, mixed>} $store_snapshot
 * @property string $delivery_mode
 * @property string $status
 * @property string $payment_method
 * @property string $payment_status
 * @property int $grand_total
 * @property int $item_count
 * @property array<string, mixed> $bill_snapshot
 * @property array<string, mixed> $address_snapshot
 * @property list<array<string, mixed>> $timeline
 * @property string|null $razorpay_order_id
 * @property string|null $cancel_reason_code
 * @property CarbonInterface|null $delivered_at
 * @property CarbonInterface|null $created_at
 */
class CustomerOrder extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'bill_snapshot' => 'array',
            'address_snapshot' => 'array',
            'store_snapshot' => 'array',
            'timeline' => 'array',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<CustomerOrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CustomerOrderItem::class, 'customer_order_id');
    }

    /** @return HasMany<CustomerOrderTransaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(CustomerOrderTransaction::class, 'customer_order_id');
    }

    /** @return HasMany<CustomerOrderInvoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(CustomerOrderInvoice::class, 'customer_order_id');
    }

    /** @return HasMany<CustomerOrderRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(CustomerOrderRefund::class, 'customer_order_id');
    }

    /** @return HasMany<CustomerOrderCreditNote, $this> */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(CustomerOrderCreditNote::class, 'customer_order_id');
    }

    /** @return HasOne<CustomerOrderDelivery, $this> */
    public function delivery(): HasOne
    {
        return $this->hasOne(CustomerOrderDelivery::class, 'customer_order_id');
    }
}
