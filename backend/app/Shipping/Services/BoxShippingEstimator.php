<?php

namespace App\Shipping\Services;

use App\Shipping\Contracts\BoxShippingEstimatorInterface;
use App\Shipping\Contracts\ShippingRateSourceInterface;
use App\Shipping\DTOs\BoxShippingEstimateDto;
use App\Shipping\Support\ShippingZone;

/**
 * Box size → courier cost: the cheapest price among the couriers in config('shipping.rate_sources') (Ekart today; a
 * quick-delivery partner is one more class there), for each kind of destination. Charged weight is the higher of the real weight and the size weight
 * (L × W × H ÷ volumetric_divisor). GST is added. Nothing is sent to any courier.
 */
class BoxShippingEstimator implements BoxShippingEstimatorInterface
{
    public const ZONES = [
        ShippingZone::LOCAL => 'Same city',
        ShippingZone::ZONAL => 'Same region',
        ShippingZone::METRO => 'Metro city',
        ShippingZone::ROI => 'Rest of India',
        ShippingZone::NE_JK => 'North-East / J&K',
    ];

    public function estimate(int $lengthCm, int $widthCm, int $heightCm, int $weightGrams, int $invoicePaise = 0, string $service = ShippingRateSourceInterface::STANDARD): BoxShippingEstimateDto
    {
        $divisor = max(1, (int) config('shipping.volumetric_divisor', 5000));
        $volumetric = (int) round(max(0, $lengthCm) * max(0, $widthCm) * max(0, $heightCm) / $divisor * 1000);
        $actual = max(0, $weightGrams);
        $chargeable = max(50, $actual, $volumetric);
        $gst = 1 + (float) config('shipping.gst_percent', 18) / 100;

        $sources = array_values(array_filter($this->sources(), fn (ShippingRateSourceInterface $s) => $s->service() === $service));
        $zones = [];
        foreach (self::ZONES as $zone => $label) {
            $best = ['prepaid' => null, 'cod' => null];
            foreach ($sources as $source) {
                foreach (['prepaid' => false, 'cod' => true] as $kind => $isCod) {
                    $price = $source->cheapestPaise($chargeable, $zone, $isCod, $invoicePaise);
                    if ($price !== null && ($best[$kind] === null || $price < $best[$kind])) {
                        $best[$kind] = $price;
                    }
                }
            }
            if ($best['prepaid'] === null) {
                continue;
            }
            $zones[$zone] = [
                'label' => $label,
                'prepaid' => (int) round($best['prepaid'] * $gst),
                'cod' => (int) round(($best['cod'] ?? $best['prepaid']) * $gst),
            ];
        }

        return new BoxShippingEstimateDto($actual, $volumetric, $chargeable, $zones);
    }

    /**
     * @return list<ShippingRateSourceInterface>
     */
    private function sources(): array
    {
        $sources = [];
        foreach ((array) config('shipping.rate_sources', [EkartRateSource::class]) as $class) {
            $source = app($class);
            if ($source instanceof ShippingRateSourceInterface) {
                $sources[] = $source;
            }
        }

        return $sources;
    }
}
