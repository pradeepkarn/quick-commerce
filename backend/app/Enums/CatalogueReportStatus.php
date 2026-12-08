<?php

namespace App\Enums;

/** Open until admin fixes the product (Fixed) or decides it is right as it is (Not changed). */
enum CatalogueReportStatus: string
{
    case Open = 'open';
    case Fixed = 'fixed';
    case NotChanged = 'not_changed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Fixed => 'Fixed',
            self::NotChanged => 'Not changed',
        };
    }
}
