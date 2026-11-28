<?php

namespace App\Shipping\Support;

/**
 * The courier's name for people: 'ekart:flat' and 'ekart:tiered' are both just "Ekart" to sellers and customers.
 */
final class CarrierLabel
{
    public static function for(string $provider): string
    {
        $carrier = explode(':', $provider, 2)[0];

        return match ($carrier) {
            'ekart' => 'Ekart',
            'shiprocket' => 'Shiprocket',
            default => ucfirst($carrier),
        };
    }
}
