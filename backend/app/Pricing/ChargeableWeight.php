<?php

namespace App\Pricing;

final readonly class ChargeableWeight
{
    public int $actualGrams;

    public int $volumetricGrams;

    public int $chargeableGrams;

    public function __construct(int $lengthCm, int $widthCm, int $heightCm, int $weightGrams)
    {
        $this->actualGrams = max(0, $weightGrams);
        $this->volumetricGrams = (int) round(max(0, $lengthCm) * max(0, $widthCm) * max(0, $heightCm) / 5000 * 1000);
        $this->chargeableGrams = max(50, $this->actualGrams, $this->volumetricGrams);
    }

    public function sizeDecides(): bool
    {
        return $this->volumetricGrams > $this->actualGrams;
    }
}
