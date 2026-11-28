<?php

namespace App\Shipping\Contracts;

use App\Shipping\Support\CarrierPriceQuote;

interface CarrierManagerInterface
{
    /**
     * Get a carrier driver instance by name, or the default configured driver.
     */
    public function driver(?string $name = null): ShippingCarrierInterface;

    /**
     * Get name of current active default carrier driver.
     */
    public function getActiveDriverName(): string;

    /**
     * The provider names new packages can be booked under for a driver: one per Ekart account
     * ('ekart:flat', 'ekart:tiered') when accounts are set up, otherwise just the driver's name.
     *
     * @return list<string>
     */
    public function providersFor(?string $name = null): array;

    /**
     * Expected price of a package on each provider new packages can be booked under, cheapest first.
     *
     * @return list<CarrierPriceQuote>
     */
    public function quotesFor(
        int $chargeableWeightGrams,
        ?string $pickupPincode,
        ?string $pickupCity,
        string $deliveryPincode,
        ?string $deliveryCity,
        bool $isCod,
        int $codAmountPaise,
    ): array;
}
