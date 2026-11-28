<?php

namespace App\Payments\Models;

use App\Payments\Enums\PaymentMode;
use Illuminate\Database\Eloquent\Model;

/**
 * Single-row payment settings, edited in admin.
 *
 * @property int $id
 * @property bool $cod_enabled
 * @property int|null $cod_max_order_paise
 * @property bool $online_enabled
 * @property string|null $online_gateway
 * @property PaymentMode $mode
 * @property int $pending_expiry_minutes
 * @property bool $cancel_fee_enabled keep the gateway fee when a customer cancels a paid order after the free window
 * @property int $cancel_free_minutes the free window after payment
 * @property string $cancel_fee_percent used when a payment has no fee recorded
 * @property string $cancel_fee_gst_percent GST on that
 * @property bool $hold_enabled hold online payments at checkout and capture them when packed
 * @property int $hold_capture_after_hours captured anyway this long after paying
 * @property int $hold_gateway_expiry_minutes the hold asked of the gateway (it gives the money back after)
 */
class PaymentSetting extends Model
{
    protected $table = 'payment_settings';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'cod_enabled',
        'cod_max_order_paise',
        'online_enabled',
        'online_gateway',
        'mode',
        'pending_expiry_minutes',
        'cancel_fee_enabled',
        'cancel_free_minutes',
        'cancel_fee_percent',
        'cancel_fee_gst_percent',
        'hold_enabled',
        'hold_capture_after_hours',
        'hold_gateway_expiry_minutes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cod_enabled' => 'boolean',
            'cod_max_order_paise' => 'integer',
            'online_enabled' => 'boolean',
            'mode' => PaymentMode::class,
            'pending_expiry_minutes' => 'integer',
            'cancel_fee_enabled' => 'boolean',
            'cancel_free_minutes' => 'integer',
            'cancel_fee_percent' => 'decimal:2',
            'cancel_fee_gst_percent' => 'decimal:2',
            'hold_enabled' => 'boolean',
            'hold_capture_after_hours' => 'integer',
            'hold_gateway_expiry_minutes' => 'integer',
        ];
    }
}
