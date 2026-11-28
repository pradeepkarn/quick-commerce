<?php

namespace App\Shipping\Support;

/**
 * What one courier account is expected to charge for a package (paise, before GST).
 */
final readonly class CarrierPriceQuote
{
    public function __construct(
        public string $provider,
        public string $label,
        public string $zone,
        public int $forwardPaise,
        public int $codPaise,
        public int $expectedRtoPaise,
    ) {}

    public function totalPaise(): int
    {
        return $this->forwardPaise + $this->codPaise + $this->expectedRtoPaise;
    }

    /**
     * Price plan cost for a package.
     *
     * @param  array<string, mixed>  $pricing  one account's 'pricing' from config('shipping.ekart_accounts')
     */
    public static function fromPricing(
        string $provider,
        string $label,
        array $pricing,
        int $chargeableWeightGrams,
        string $zone,
        bool $isCod,
        int $codAmountPaise,
        float $expectedRtoPercent,
    ): self {
        $grams = max(1, $chargeableWeightGrams);

        if (($pricing['type'] ?? 'flat') === 'zonal') {
            $zones = (array) ($pricing['zones'] ?? []);
            [$first, $extra] = array_values((array) ($zones[$zone] ?? $zones[ShippingZone::ROI] ?? [0, 0]));
            $step = max(1, (int) ($pricing['step_grams'] ?? 500));
            $extraSteps = (int) max(0, ceil(($grams - (int) ($pricing['first_grams'] ?? 500)) / $step));
            $forward = (int) $first + $extraSteps * (int) $extra;
        } else {
            $step = max(1, (int) ($pricing['extra_step_grams'] ?? 1000));
            $extraSteps = (int) max(0, ceil(($grams - (int) ($pricing['base_up_to_grams'] ?? 0)) / $step));
            $forward = (int) ($pricing['base_paise'] ?? 0) + $extraSteps * (int) ($pricing['extra_paise'] ?? 0);
        }

        $cod = 0;
        if ($isCod) {
            $cod = max(
                (int) ($pricing['cod_fixed_paise'] ?? 0),
                (int) ceil($codAmountPaise * (float) ($pricing['cod_percent'] ?? 0) / 100),
            );
        }

        $rtoCost = ($pricing['rto'] ?? 'forward') === 'free' ? 0 : $forward;
        $expectedRto = (int) round($rtoCost * max(0.0, $expectedRtoPercent) / 100);

        return new self($provider, $label, $zone, $forward, $cod, $expectedRto);
    }
}
