<?php

namespace App\Shipping\Contracts;

/**
 * One courier's price list, as the box estimate reads it (docs/prompts/settlement-pricing.md). Ekart is the first;
 * another courier (or a same-day partner such as Shadowfax or Porter) adds a class and lists it in
 * config('shipping.rate_sources'). Must not call the courier: estimates run on every keystroke.
 */
interface ShippingRateSourceInterface
{
    /** Normal delivery: its price is built into the product price */
    public const STANDARD = 'standard';

    /** Same-day or quick delivery in one city: a paid extra the customer chooses, never built into the price */
    public const SAME_DAY = 'same_day';

    /** STANDARD or SAME_DAY */
    public function service(): string;

    /** Short name, e.g. "Ekart" */
    public function name(): string;

    /**
     * The cheapest price (paise, before GST) this courier would charge to deliver a box of this charged weight to this
     * kind of destination (App\Shipping\Support\ShippingZone), or null when it does not deliver there (a same-day
     * partner answers only for ShippingZone::LOCAL).
     */
    public function cheapestPaise(int $chargeableGrams, string $zone, bool $isCod, int $invoicePaise): ?int;
}
