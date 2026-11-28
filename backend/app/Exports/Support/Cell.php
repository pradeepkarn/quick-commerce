<?php

namespace App\Exports\Support;

use App\Exports\DTOs\ExportFilters;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Cell values in the fixed export format: rupees with 2 decimals, display timezone dates, enum labels.
 */
final class Cell
{
    /**
     * 123450 paise → "1234.50"; negative stays negative.
     */
    public static function money(?int $paise): ?string
    {
        if ($paise === null) {
            return null;
        }

        $sign = $paise < 0 ? '-' : '';
        $paise = abs($paise);

        return sprintf('%s%d.%02d', $sign, intdiv($paise, 100), $paise % 100);
    }

    /**
     * "2026-11-06 14:05" in the display timezone.
     */
    public static function dateTime(?DateTimeInterface $value): ?string
    {
        return $value ? Carbon::instance($value)->setTimezone(ExportFilters::timezone())->format('Y-m-d H:i') : null;
    }

    /**
     * "2026-11-06" in the display timezone. A date with no time (a cutoff or invoice date) is written as stored.
     */
    public static function date(?DateTimeInterface $value, bool $convert = true): ?string
    {
        if (! $value) {
            return null;
        }

        $date = Carbon::instance($value);

        return ($convert ? $date->setTimezone(ExportFilters::timezone()) : $date)->format('Y-m-d');
    }

    /**
     * An enum's label() when it has one, else its value.
     */
    public static function label(?BackedEnum $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return method_exists($value, 'label') ? (string) $value->label() : (string) $value->value;
    }
}
