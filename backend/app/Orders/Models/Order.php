<?php

namespace App\Orders\Models;

use App\Models\User;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Enums\RefundStatus;
use App\Shared\Concerns\ExcludesHiddenOrders;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $order_number
 * @property int $user_id
 * @property string $checkout_intent_id
 * @property string $source
 * @property OrderStatus $status
 * @property array<string, mixed> $delivery_address
 * @property string $delivery_state
 * @property PaymentMethod $payment_method
 * @property PaymentStatus $payment_status
 * @property int $items_mrp_total
 * @property int $discount_total
 * @property int $delivery_fee
 * @property int $grand_total
 * @property Carbon $placed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read Collection<int, SellerOrder> $sellerOrders
 */
class Order extends Model
{
    use ExcludesHiddenOrders;

    /** Test and archived orders are hidden from everyone but admin (docs/prompts/order-admin-actions.md). */
    public const HIDDEN_ORDER_LINK = 'self';

    use HasUlids {
        HasUlids::resolveRouteBindingQuery as ulidRouteBindingQuery;
    }

    /**
     * Admin opens test and archived orders by their address (admin/orders/{order}); every other route keeps them out.
     *
     * @param  mixed  $query
     * @param  mixed  $value
     * @param  string|null  $field
     * @return mixed
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        if (request()->routeIs('admin.*')) {
            $query = $query->withoutGlobalScope(self::HIDDEN_ORDERS_SCOPE);
        }

        return $this->ulidRouteBindingQuery($query, $value, $field);
    }

    protected $table = 'orders';

    protected $fillable = [
        'id',
        'order_number',
        'user_id',
        'checkout_intent_id',
        'status',
        'delivery_address',
        'delivery_state',
        'payment_method',
        'payment_status',
        'items_mrp_total',
        'discount_total',
        'coupon_code',
        'coupon_discount_total',
        'delivery_fee',
        'grand_total',
        'placed_at',
        'source',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'payment_method' => PaymentMethod::class,
            'payment_status' => PaymentStatus::class,
            'delivery_address' => 'array',
            'placed_at' => 'datetime',
            'items_mrp_total' => 'integer',
            'discount_total' => 'integer',
            'coupon_discount_total' => 'integer',
            'delivery_fee' => 'integer',
            'grand_total' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<CustomerRefund, $this>
     */
    public function customerRefunds(): HasMany
    {
        return $this->hasMany(CustomerRefund::class, 'order_id');
    }

    /**
     * The payment as customers and admin read it (docs/prompts/order-alerts.md, R1): "Refunded" when refunds paid cover
     * the order, "Partly refunded", "Refund in progress" while the gateway works on one, else the stored status. The
     * stored payment status itself never changes.
     */
    public function paymentLabel(): string
    {
        if ($this->payment_status !== PaymentStatus::Completed) {
            return $this->payment_status->label();
        }

        $refunds = $this->relationLoaded('customerRefunds')
            ? $this->customerRefunds
            : $this->customerRefunds()->get(['id', 'order_id', 'status', 'amount_paise']);
        $paid = (int) $refunds->where('status', RefundStatus::Paid)->sum('amount_paise');

        return match (true) {
            $paid > 0 && $paid >= $this->grand_total => 'Refunded',
            $paid > 0 => 'Partly refunded',
            $refunds->contains(fn (CustomerRefund $r) => $r->status === RefundStatus::Processing) => 'Refund in progress',
            default => $this->payment_status->label(),
        };
    }

    /**
     * @return HasMany<SellerOrder, $this>
     */
    public function sellerOrders(): HasMany
    {
        return $this->hasMany(SellerOrder::class, 'order_id');
    }
}
