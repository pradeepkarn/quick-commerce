<?php

namespace App\Payments\Models;

use App\Orders\Models\Order;
use App\Payments\Enums\PaymentAttemptStatus;
use App\Payments\Enums\PaymentMode;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One payment attempt with a gateway for an order.
 *
 * @property string $id
 * @property string $order_id
 * @property string $gateway
 * @property PaymentMode $mode
 * @property string $gateway_order_id
 * @property string|null $gateway_payment_id
 * @property string|null $method_detail
 * @property int $amount_paise
 * @property string $currency
 * @property PaymentAttemptStatus $status
 * @property string|null $failure_reason
 * @property string|null $flag
 * @property string|null $flag_note
 * @property Carbon|null $flag_resolved_at
 * @property int|null $flag_resolved_by_admin_id
 * @property string|null $gateway_refund_id
 * @property Carbon|null $captured_at
 * @property int|null $gateway_fee_paise the gateway's whole charge on this payment, GST included (Razorpay `fee`)
 * @property int|null $gateway_tax_paise the GST part of that charge (Razorpay `tax`)
 * @property string|null $capture_mode `manual`: held at checkout, captured when packed (docs/prompts/hold-capture.md)
 * @property Carbon|null $held_at when the customer paid (authorised) on a held payment
 * @property Carbon|null $capture_by captured by then even if nothing is packed
 * @property string|null $capture_error the last capture attempt that failed
 * @property Carbon|null $hold_released_at never captured: every package was cancelled, the gateway returns it
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order $order
 */
class Payment extends Model
{
    use HasUlids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'gateway',
        'mode',
        'gateway_order_id',
        'gateway_payment_id',
        'method_detail',
        'amount_paise',
        'currency',
        'status',
        'failure_reason',
        'flag',
        'flag_note',
        'flag_resolved_at',
        'flag_resolved_by_admin_id',
        'gateway_refund_id',
        'captured_at',
        'expires_at',
        'gateway_fee_paise',
        'gateway_tax_paise',
        'capture_mode',
        'held_at',
        'capture_by',
        'capture_error',
        'hold_released_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mode' => PaymentMode::class,
            'status' => PaymentAttemptStatus::class,
            'amount_paise' => 'integer',
            'gateway_fee_paise' => 'integer',
            'gateway_tax_paise' => 'integer',
            'held_at' => 'datetime',
            'capture_by' => 'datetime',
            'hold_released_at' => 'datetime',
            'captured_at' => 'datetime',
            'expires_at' => 'datetime',
            'flag_resolved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public const CAPTURE_MANUAL = 'manual';

    /** Authorised at checkout and not captured yet (nor given back): the money is held for this order. */
    public function isHeld(): bool
    {
        return $this->capture_mode === self::CAPTURE_MANUAL
            && $this->status === PaymentAttemptStatus::Authorized
            && $this->held_at !== null
            && $this->hold_released_at === null;
    }

    /** When the customer paid: authorised for a held payment, captured otherwise. */
    public function paidAt(): ?CarbonInterface
    {
        return $this->held_at ?? $this->captured_at;
    }
}
