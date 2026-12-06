<?php

namespace App\Billing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The GST tax invoice for one subscription charge (or a manual payment), from the platform to the merchant.
 *
 * @property string $id
 * @property string|null $merchant_subscription_id
 * @property int $merchant_id
 * @property string $number
 * @property string $plan_name
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 * @property int $taxable_paise
 * @property int $cgst_paise
 * @property int $sgst_paise
 * @property int $igst_paise
 * @property int $total_paise
 * @property string $sac
 * @property string $gst_rate
 * @property array{legal_name: string, gstin: string, address: string, state: string} $supplier
 * @property array{legal_name: string, gstin: string|null, address: string, state: string} $recipient
 * @property string|null $razorpay_payment_id
 * @property string|null $manual_reference
 * @property Carbon $issued_at
 */
class SubscriptionInvoice extends Model
{
    use HasUlids;

    /** @var list<string> */
    protected $fillable = [
        'merchant_subscription_id', 'merchant_id', 'number', 'plan_name', 'period_start', 'period_end', 'taxable_paise',
        'cgst_paise', 'sgst_paise', 'igst_paise', 'total_paise', 'sac', 'gst_rate', 'supplier', 'recipient',
        'razorpay_payment_id', 'manual_reference', 'issued_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'taxable_paise' => 'integer',
            'cgst_paise' => 'integer',
            'sgst_paise' => 'integer',
            'igst_paise' => 'integer',
            'total_paise' => 'integer',
            'supplier' => 'array',
            'recipient' => 'array',
            'issued_at' => 'datetime',
        ];
    }

    public function gstPaise(): int
    {
        return $this->cgst_paise + $this->sgst_paise + $this->igst_paise;
    }
}
