<?php

namespace App\Shipping\Contracts;

use App\Shipping\DTOs\BoxShippingEstimateDto;

/**
 * What a packed box would cost to deliver, from its size and weight, without calling any courier.
 */
interface BoxShippingEstimatorInterface
{
    /**
     * @param  int  $invoicePaise  the value inside (for cash-on-delivery charges)
     * @param  string  $service  ShippingRateSourceInterface::STANDARD (built into prices) or ::SAME_DAY
     */
    public function estimate(int $lengthCm, int $widthCm, int $heightCm, int $weightGrams, int $invoicePaise = 0, string $service = ShippingRateSourceInterface::STANDARD): BoxShippingEstimateDto;
}
