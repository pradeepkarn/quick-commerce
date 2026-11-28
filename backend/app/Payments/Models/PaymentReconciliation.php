<?php

namespace App\Payments\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * A daily check of our payments against the gateway's records.
 *
 * @property int $id
 * @property string $gateway
 * @property string $mode
 * @property CarbonInterface $for_date
 * @property int $gateway_captured
 * @property int $matched
 * @property list<array{type: string, gateway_payment_id: string|null, gateway_order_id: string|null, amount_paise: int, note: string}> $issues
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class PaymentReconciliation extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['gateway', 'mode', 'for_date', 'gateway_captured', 'matched', 'issues'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'for_date' => 'date',
            'gateway_captured' => 'integer',
            'matched' => 'integer',
            'issues' => 'array',
        ];
    }
}
