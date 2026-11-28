<?php

namespace App\Shipping\Support;

/**
 * Courier delivery zone between a pickup and a delivery address, as courier price plans use them:
 * local (same city), zonal (same region), metro (metro to metro), ne_jk (North East, Jammu & Kashmir,
 * Ladakh, Sikkim, Andaman) and roi (rest of India).
 *
 * This is worked out from PIN codes and is close to, but not the same as, the courier's own zone list
 * (Ekart: "Pincode Zone Mapping" on the pricing page). It is only used to compare price plans.
 */
final class ShippingZone
{
    public const LOCAL = 'local';

    public const ZONAL = 'zonal';

    public const METRO = 'metro';

    public const NE_JK = 'ne_jk';

    public const ROI = 'roi';

    /** First three PIN digits of the metro cities (Delhi NCR, Mumbai, Bengaluru, Chennai, Kolkata, Hyderabad, Pune, Ahmedabad) */
    private const METRO_PREFIXES = ['110', '121', '122', '201', '400', '401', '560', '600', '700', '500', '411', '380'];

    /** North East, Sikkim, Jammu & Kashmir, Ladakh, Andaman & Nicobar */
    private const NE_JK_PREFIXES = ['78', '79', '18', '19', '737', '744'];

    public static function between(?string $pickupPincode, ?string $pickupCity, ?string $deliveryPincode, ?string $deliveryCity): string
    {
        $from = self::digits($pickupPincode);
        $to = self::digits($deliveryPincode);

        if (strlen($to) !== 6) {
            return self::ROI;
        }

        if (strlen($from) === 6 && (substr($from, 0, 3) === substr($to, 0, 3) || self::sameCity($pickupCity, $deliveryCity))) {
            return self::LOCAL;
        }

        if (self::startsWithAny($to, self::NE_JK_PREFIXES)) {
            return self::NE_JK;
        }

        if (strlen($from) !== 6) {
            return self::ROI;
        }

        // Same postal zone (first PIN digit): the courier's regional rate
        if ($from[0] === $to[0]) {
            return self::ZONAL;
        }

        if (in_array(substr($from, 0, 3), self::METRO_PREFIXES, true) && in_array(substr($to, 0, 3), self::METRO_PREFIXES, true)) {
            return self::METRO;
        }

        return self::ROI;
    }

    private static function digits(?string $pincode): string
    {
        return (string) preg_replace('/\D/', '', (string) $pincode);
    }

    private static function sameCity(?string $a, ?string $b): bool
    {
        $a = mb_strtolower(trim((string) $a));
        $b = mb_strtolower(trim((string) $b));

        return $a !== '' && $a === $b;
    }

    /**
     * @param  list<string>  $prefixes
     */
    private static function startsWithAny(string $pincode, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($pincode, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
