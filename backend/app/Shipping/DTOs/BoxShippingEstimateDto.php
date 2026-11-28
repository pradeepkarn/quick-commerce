<?php

namespace App\Shipping\DTOs;

/**
 * What delivering one box would cost on the cheapest courier plan, for each kind of destination (docs/prompts/
 * settlement-pricing.md). Money in paise, GST included. No courier is called: worked out from the plans in
 * config('shipping.ekart_accounts').
 */
final readonly class BoxShippingEstimateDto
{
    /**
     * @param  array<string, array{label: string, prepaid: int, cod: int}>  $zones  zone code => cost
     */
    public function __construct(
        public int $actualGrams,
        public int $volumetricGrams,
        public int $chargeableGrams,
        public array $zones,
    ) {}

    public function minPaise(): int
    {
        return $this->zones === [] ? 0 : min(array_column($this->zones, 'prepaid'));
    }

    public function maxPaise(): int
    {
        return $this->zones === [] ? 0 : max(array_merge(array_column($this->zones, 'prepaid'), array_column($this->zones, 'cod')));
    }

    /** The average cost across India, paid online (each kind of destination counts once) */
    public function averagePaise(): int
    {
        return $this->zones === [] ? 0 : (int) round(array_sum(array_column($this->zones, 'prepaid')) / count($this->zones));
    }

    /** The size, not the weight, decides the cost */
    public function sizeDecides(): bool
    {
        return $this->volumetricGrams > $this->actualGrams;
    }
}
