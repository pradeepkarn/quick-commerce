<?php

namespace App\Makers;

use App\Makers\Models\MakerSetting;

/**
 * What Khilauna buys a maker's piece for (docs/prompts/artisan-makers.md, A2): the customer's price, less the GST
 * Khilauna owes on it, its fee (on the price after GST), the payment gateway (on the price) with the GST it charges
 * on that, and a fixed shipping amount by weight. Always "our purchase price", never a commission on the maker's sale. Money in paise.
 */
class PayoutCalculator
{
    public function __construct(private readonly ?MakerSetting $settings = null) {}

    /**
     * @return array{price: int, gst: int, after_gst: int, fee: int, gateway: int, gateway_gst: int, shipping: int, payout: int, gst_rate: float, fee_percent: float, gateway_percent: float, gateway_gst_percent: float, weight_grams: int|null, weight_assumed: bool}
     */
    public function breakdown(int $pricePaise, float $gstRate, ?float $weightKg): array
    {
        $settings = $this->settings ?? MakerSetting::current();
        $afterGst = (int) round($pricePaise * 100 / (100 + $gstRate));
        $feePercent = (float) $settings->fee_percent;
        $gatewayPercent = (float) $settings->gateway_percent;
        $gatewayGstPercent = (float) $settings->gateway_gst_percent;
        $fee = (int) round($afterGst * $feePercent / 100);
        $gateway = (int) round($pricePaise * $gatewayPercent / 100);
        // The gateway charges GST on its fee (owner, 2026-11-22)
        $gatewayGst = (int) round($gateway * $gatewayGstPercent / 100);
        $grams = $weightKg !== null && $weightKg > 0 ? (int) round($weightKg * 1000) : null;
        $shipping = $this->shipping($grams, $settings);

        return [
            'price' => $pricePaise,
            'gst' => $pricePaise - $afterGst,
            'after_gst' => $afterGst,
            'fee' => $fee,
            'gateway' => $gateway,
            'gateway_gst' => $gatewayGst,
            'shipping' => $shipping,
            'payout' => max(0, $afterGst - $fee - $gateway - $gatewayGst - $shipping),
            'gst_rate' => $gstRate,
            'fee_percent' => $feePercent,
            'gateway_percent' => $gatewayPercent,
            'gateway_gst_percent' => $gatewayGstPercent,
            'weight_grams' => $grams,
            // No weight on the product: the smallest slab is used until one is set
            'weight_assumed' => $grams === null,
        ];
    }

    /**
     * The same sums backwards (A4b): the customer price needed for the maker to get at least this payout, in whole
     * rupees ending in 9 (₹1,199). Null when no sensible price gets there (rates that leave nothing for the maker).
     */
    public function priceForPayout(int $payoutPaise, float $gstRate, ?float $weightKg): ?int
    {
        $settings = $this->settings ?? MakerSetting::current();
        $keep = 100 / (100 + $gstRate) * (1 - (float) $settings->fee_percent / 100)
            - (float) $settings->gateway_percent / 100 * (1 + (float) $settings->gateway_gst_percent / 100);
        if ($keep <= 0) {
            return null;
        }
        $grams = $weightKg !== null && $weightKg > 0 ? (int) round($weightKg * 1000) : null;
        $estimate = ($payoutPaise + $this->shipping($grams, $settings)) / $keep;

        // Start a little below the estimate (rounding), then step up ₹10 at a time to the first price ending in 9
        $rupees = max(9, (int) (floor(($estimate / 100 - 20) / 10) * 10 + 9));
        for ($i = 0; $i < 50; $i++, $rupees += 10) {
            if ($this->breakdown($rupees * 100, $gstRate, $weightKg)['payout'] >= $payoutPaise) {
                return $rupees * 100;
            }
        }

        return null;
    }

    /**
     * The weight a courier charges for (kg): the packed weight or the box size (L × W × H ÷ divisor), whichever is more.
     * A big, light piece (a framed painting) is charged for its box. Null when neither is known.
     *
     * @param  array<string, mixed>|null  $boxCm  ['length' => .., 'width' => .., 'height' => ..]
     */
    public static function chargedKg(?float $weightKg, ?array $boxCm): ?float
    {
        $l = (float) ($boxCm['length'] ?? 0);
        $w = (float) ($boxCm['width'] ?? 0);
        $h = (float) ($boxCm['height'] ?? 0);
        $volumetric = $l > 0 && $w > 0 && $h > 0 ? $l * $w * $h / max(1, (int) config('shipping.volumetric_divisor', 5000)) : null;
        $actual = $weightKg !== null && $weightKg > 0 ? $weightKg : null;
        if ($actual === null && $volumetric === null) {
            return null;
        }

        return max((float) $actual, (float) $volumetric);
    }

    /** The fixed shipping amount for a weight: the first slab it fits, then a step for each 500 g above the last. */
    public function shipping(?int $grams, MakerSetting $settings): int
    {
        $slabs = $settings->slabs();
        if ($slabs === []) {
            return 0;
        }
        if ($grams === null) {
            return $slabs[0]['paise'];
        }
        foreach ($slabs as $slab) {
            if ($grams <= $slab['up_to_grams']) {
                return $slab['paise'];
            }
        }
        $last = $slabs[array_key_last($slabs)];

        return $last['paise'] + (int) ceil(($grams - $last['up_to_grams']) / 500) * $settings->extra_per_500g_paise;
    }
}
