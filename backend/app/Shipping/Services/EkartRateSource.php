<?php

namespace App\Shipping\Services;

use App\Shipping\Contracts\ShippingRateSourceInterface;
use App\Shipping\Support\CarrierPriceQuote;

/**
 * Ekart's price plans from config('shipping.ekart_accounts'): the cheapest account, as bookings pick it.
 */
class EkartRateSource implements ShippingRateSourceInterface
{
    public function service(): string
    {
        return self::STANDARD;
    }

    public function name(): string
    {
        return 'Ekart';
    }

    public function cheapestPaise(int $chargeableGrams, string $zone, bool $isCod, int $invoicePaise): ?int
    {
        $costs = [];
        foreach ((array) config('shipping.ekart_accounts', []) as $key => $account) {
            $pricing = (array) ($account['pricing'] ?? []);
            if ($pricing === []) {
                continue;
            }
            $costs[] = CarrierPriceQuote::fromPricing(
                'ekart:'.$key, '', $pricing, $chargeableGrams, $zone, $isCod, $invoicePaise,
                (float) config($isCod ? 'shipping.expected_rto_percent.cod' : 'shipping.expected_rto_percent.prepaid', 0),
            )->totalPaise();
        }

        return $costs === [] ? null : min($costs);
    }
}
