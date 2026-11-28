<?php

namespace App\Payments\Enums;

/**
 * State of one payment attempt with a gateway (a `payments` row). An order can have several attempts; at most one is captured.
 */
enum PaymentAttemptStatus: string
{
    case Created = 'created';
    case Authorized = 'authorized';
    case Captured = 'captured';
    case Failed = 'failed';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Started',
            self::Authorized => 'Authorised',
            self::Captured => 'Paid',
            self::Failed => 'Failed',
            self::Expired => 'Expired',
        };
    }
}
