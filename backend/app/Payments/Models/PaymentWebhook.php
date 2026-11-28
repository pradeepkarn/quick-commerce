<?php

namespace App\Payments\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A gateway webhook as received, stored once per event id so a repeat is processed once.
 *
 * @property int $id
 * @property string $gateway
 * @property string $event_id
 * @property string $event_type
 * @property string|null $payment_id
 * @property array<string, mixed> $payload
 * @property Carbon|null $processed_at
 * @property string|null $error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PaymentWebhook extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'gateway',
        'event_id',
        'event_type',
        'payment_id',
        'payload',
        'processed_at',
        'error',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
