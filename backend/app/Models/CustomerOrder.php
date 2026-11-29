<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerOrder extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'bill_snapshot' => 'array',
            'address_snapshot' => 'array',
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

    /** @return \Illuminate\Database\Eloquent\Relations\HasOne<CustomerOrderDelivery, $this> */
    public function delivery(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(CustomerOrderDelivery::class, 'customer_order_id');
    }
}
