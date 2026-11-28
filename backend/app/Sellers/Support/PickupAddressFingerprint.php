<?php

namespace App\Sellers\Support;

use Illuminate\Support\Str;

/**
 * Identifies a pickup address: the same address always gives the same fingerprint, whatever its spacing, letter
 * case or punctuation. Courier warehouses are registered once per seller and fingerprint.
 */
final class PickupAddressFingerprint
{
    public static function of(?string ...$parts): string
    {
        $normal = collect($parts)
            ->map(fn ($part) => Str::of((string) $part)->lower()->squish()->replaceMatches('/[^\p{L}\p{N} ]/u', '')->toString())
            ->join('|');

        return hash('sha256', $normal);
    }
}
