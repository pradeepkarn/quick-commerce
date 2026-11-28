<?php

namespace App\Support;

/**
 * GST state codes (the first two digits of a GSTIN), printed with the state name on tax invoices and credit notes.
 * Names match CustomerAddressRules::STATES.
 */
final class GstStateCodes
{
    public const CODES = [
        'Jammu and Kashmir' => '01',
        'Himachal Pradesh' => '02',
        'Punjab' => '03',
        'Chandigarh' => '04',
        'Uttarakhand' => '05',
        'Haryana' => '06',
        'Delhi' => '07',
        'Rajasthan' => '08',
        'Uttar Pradesh' => '09',
        'Bihar' => '10',
        'Sikkim' => '11',
        'Arunachal Pradesh' => '12',
        'Nagaland' => '13',
        'Manipur' => '14',
        'Mizoram' => '15',
        'Tripura' => '16',
        'Meghalaya' => '17',
        'Assam' => '18',
        'West Bengal' => '19',
        'Jharkhand' => '20',
        'Odisha' => '21',
        'Chhattisgarh' => '22',
        'Madhya Pradesh' => '23',
        'Gujarat' => '24',
        'Dadra and Nagar Haveli and Daman and Diu' => '26',
        'Maharashtra' => '27',
        'Karnataka' => '29',
        'Goa' => '30',
        'Lakshadweep' => '31',
        'Kerala' => '32',
        'Tamil Nadu' => '33',
        'Puducherry' => '34',
        'Andaman and Nicobar Islands' => '35',
        'Telangana' => '36',
        'Andhra Pradesh' => '37',
        'Ladakh' => '38',
    ];

    public static function for(?string $state): ?string
    {
        if ($state === null || trim($state) === '') {
            return null;
        }

        $wanted = mb_strtolower(trim($state));

        foreach (self::CODES as $name => $code) {
            if (mb_strtolower($name) === $wanted) {
                return $code;
            }
        }

        return null;
    }

    /**
     * "Maharashtra (27)", or the name alone when the code is unknown.
     */
    public static function label(?string $state): string
    {
        $code = self::for($state);

        return trim((string) $state).($code ? " ({$code})" : '');
    }
}
