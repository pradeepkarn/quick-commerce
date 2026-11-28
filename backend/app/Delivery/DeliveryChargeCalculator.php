<?php

namespace App\Delivery;

use App\Delivery\Models\DeliveryChargeSetting;
use App\Models\Listing;
use App\Models\ProductVariant;
use App\Orders\Contracts\PackagePickupInterface;

/**
 * Delivery charges (docs/prompts/delivery-charges.md). One place works out what the customer pays per package, so the
 * checkout total and the placed order always agree.
 *
 * - A package pays by packed weight: up to the first slab, up to the second slab, then each further step.
 * - A package whose light items are worth the free-delivery value (after coupon) ships free up to the free weight;
 *   heavier pays for the extra weight only, in steps.
 * - Heavy items (vertical tick) never count towards free delivery, and a package never pays less than its heavy items
 *   would on their own.
 * - With the switch off every package is free, as before.
 */
class DeliveryChargeCalculator
{
    /** Used when a variant has no weight, as the courier booking does */
    public const DEFAULT_ITEM_GRAMS = 500;

    private ?DeliveryChargeSetting $settings = null;

    public function settings(): DeliveryChargeSetting
    {
        return $this->settings ??= DeliveryChargeSetting::current();
    }

    public function enabled(): bool
    {
        // Settlement pricing builds shipping into every price, so a delivery line would charge it twice
        return $this->settings()->enabled && ! config('pricing.live');
    }

    /**
     * The delivery line for a cart line. The package key matches how OrderService::place splits packages (seller, then
     * where it ships from).
     */
    public function lineFor(Listing $listing, int $qty, int $valuePaise): DeliveryLine
    {
        $pickup = app(PackagePickupInterface::class)->pickupFor($listing);
        $variant = $listing->variant;

        return new DeliveryLine(
            listingId: (int) $listing->id,
            packageKey: $listing->seller_profile_id.($pickup !== null ? '|'.$pickup->key : ''),
            sellerProfileId: (int) $listing->seller_profile_id,
            valuePaise: max(0, $valuePaise),
            weightGrams: self::unitGrams($variant) * max(1, $qty),
            heavy: (bool) $variant->product->vertical?->is_heavy,
        );
    }

    /**
     * Packed weight of one unit in grams: the variant weight (up to 20 treated as kg, as the courier booking does) or its
     * volume weight (cm³ ÷ 5), whichever is more.
     */
    public static function unitGrams(?ProductVariant $variant): int
    {
        $raw = $variant?->weight;
        $grams = ($raw !== null && $raw > 0) ? (int) ($raw <= 20 ? round($raw * 1000) : round($raw)) : self::DEFAULT_ITEM_GRAMS;

        $dims = is_array($variant?->dimensions) ? $variant->dimensions : [];
        $l = (float) ($dims['length'] ?? 0);
        $w = (float) ($dims['width'] ?? 0);
        $h = (float) ($dims['height'] ?? 0);
        if ($l > 0 && $w > 0 && $h > 0) {
            $grams = max($grams, (int) ceil($l * $w * $h / 5));
        }

        return max(50, $grams);
    }

    /**
     * @param  iterable<DeliveryLine>  $lines
     * @return array<string, PackageDeliveryCharge> by package key, in the order the packages first appear
     */
    public function forLines(iterable $lines): array
    {
        /** @var array<string, list<DeliveryLine>> $packages */
        $packages = [];
        foreach ($lines as $line) {
            $packages[$line->packageKey][] = $line;
        }

        $charges = [];
        foreach ($packages as $key => $packageLines) {
            $charges[$key] = $this->forPackage((string) $key, $packageLines);
        }

        return $charges;
    }

    /**
     * @param  iterable<DeliveryLine>  $lines
     */
    public function total(iterable $lines): int
    {
        return array_sum(array_map(fn (PackageDeliveryCharge $c) => $c->chargePaise, $this->forLines($lines)));
    }

    /**
     * @param  list<DeliveryLine>  $lines  one package
     */
    public function forPackage(string $key, array $lines): PackageDeliveryCharge
    {
        $totalGrams = 0;
        $heavyGrams = 0;
        $lightGrams = 0;
        $lightValue = 0;
        foreach ($lines as $line) {
            $totalGrams += $line->weightGrams;
            if ($line->heavy) {
                $heavyGrams += $line->weightGrams;
            } else {
                $lightGrams += $line->weightGrams;
                $lightValue += $line->valuePaise;
            }
        }
        $sellerId = $lines[0]->sellerProfileId ?? 0;

        if (! $this->enabled()) {
            return new PackageDeliveryCharge($key, $sellerId, 0, $totalGrams, true, null);
        }

        $s = $this->settings();
        $full = $this->slabCharge($totalGrams);
        $heavyFloor = $heavyGrams > 0 ? $this->slabCharge($heavyGrams) : 0;
        $threshold = $s->free_above_paise;

        if ($threshold !== null && $lightGrams > 0 && $lightValue >= $threshold) {
            $allowance = min($lightGrams, $s->free_up_to_grams);
            $charge = max($heavyFloor, $this->stepCharge($totalGrams - $allowance));

            return new PackageDeliveryCharge($key, $sellerId, min($charge, $full), $totalGrams, true, null);
        }

        // How much more of light items would bring free delivery, if that lowers the charge
        $addForFree = null;
        if ($threshold !== null) {
            $allowance = min(max($lightGrams, 1), $s->free_up_to_grams);
            $freeCharge = max($heavyFloor, $this->stepCharge($totalGrams - $allowance));
            if ($freeCharge < $full) {
                $addForFree = max(1, $threshold - $lightValue);
            }
        }

        return new PackageDeliveryCharge($key, $sellerId, $full, $totalGrams, false, $addForFree);
    }

    /** The full charge for a package of this weight. */
    public function slabCharge(int $grams): int
    {
        $s = $this->settings();
        if ($grams <= $s->first_slab_grams) {
            return $s->first_slab_paise;
        }
        if ($grams <= $s->second_slab_grams) {
            return $s->second_slab_paise;
        }

        return $s->second_slab_paise + $this->stepCharge($grams - $s->second_slab_grams);
    }

    /** Each step (or part of one) of extra weight. */
    public function stepCharge(int $grams): int
    {
        $s = $this->settings();
        if ($grams <= 0) {
            return 0;
        }

        return (int) ceil($grams / max(1, $s->step_grams)) * $s->step_paise;
    }
}
