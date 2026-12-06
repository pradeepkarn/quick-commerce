<?php

namespace App\Billing\Enums;

enum SubscriptionStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Lapsed = 'lapsed';
    case Cancelled = 'cancelled';
    case Complimentary = 'complimentary';

    public function label(): string
    {
        return match ($this) {
            self::Trialing => 'Free trial',
            self::Active => 'Active',
            self::PastDue => 'Payment due',
            self::Lapsed => 'Paused (unpaid)',
            self::Cancelled => 'Cancelled',
            self::Complimentary => 'Complimentary',
        };
    }

    /** May sell: lapsed and cancelled merchants are read-only (Phase 3 enforces it). */
    public function isServing(): bool
    {
        return ! in_array($this, [self::Lapsed, self::Cancelled], true);
    }
}
