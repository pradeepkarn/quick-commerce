<?php

namespace App\Payments\Enums;

enum PaymentMode: string
{
    case Test = 'test';
    case Live = 'live';

    public function label(): string
    {
        return match ($this) {
            self::Test => 'Test (demo keys, no real money)',
            self::Live => 'Live (real payments)',
        };
    }
}
