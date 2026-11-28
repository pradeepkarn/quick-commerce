<?php

namespace App\Pricing;

use App\Models\Listing;
use App\Models\ProductVariant;
use App\Pricing\Models\ListingPriceChange;
use App\Shipping\DTOs\BoxShippingEstimateDto;
use DomainException;

/**
 * Settlement pricing F2 (docs/prompts/settlement-pricing.md) for real listings: the packed box of a variant, what the
 * seller gets at a listing's price, the price that gives what they want, and the price log.
 */
class ListingPricer
{
    public const UPDATED = 'updated';

    public const UNCHANGED = 'unchanged';

    public const ABOVE_MRP = 'above_mrp';

    public const NO_BOX = 'no_box';

    public const NO_SETTLEMENT = 'no_settlement';

    public function __construct(private readonly SettlementPriceCalculator $calculator) {}

    /** Packed weight in grams (a variant weight up to 20 is kg, as the courier booking reads it), or null when not set */
    public static function packedGrams(ProductVariant $variant): ?int
    {
        $raw = $variant->weight;
        if ($raw === null || $raw <= 0) {
            return null;
        }

        return (int) ($raw <= 20 ? round($raw * 1000) : round($raw));
    }

    /**
     * The packed box in cm, or null when any side is missing.
     *
     * @return array{length: int, width: int, height: int}|null
     */
    public static function boxCm(ProductVariant $variant): ?array
    {
        $dims = is_array($variant->dimensions) ? $variant->dimensions : [];
        $box = ['length' => (int) ceil((float) ($dims['length'] ?? 0)), 'width' => (int) ceil((float) ($dims['width'] ?? 0)), 'height' => (int) ceil((float) ($dims['height'] ?? 0))];

        return min($box) > 0 ? $box : null;
    }

    public static function hasPacking(ProductVariant $variant): bool
    {
        return self::packedGrams($variant) !== null && self::boxCm($variant) !== null;
    }

    public function boxFor(ProductVariant $variant): ?BoxShippingEstimateDto
    {
        $box = self::boxCm($variant);
        $grams = self::packedGrams($variant);
        if ($box === null || $grams === null) {
            return null;
        }

        return $this->calculator->box($box['length'], $box['width'], $box['height'], $grams);
    }

    /** What the seller gets at the listing's current price (null without a packed box or a fee schedule) */
    public function quote(Listing $listing, ?int $customerPricePaise = null): ?SettlementPrice
    {
        $box = $this->boxFor($listing->variant);
        if ($box === null) {
            return null;
        }
        [$gst, $verticalId, $hasPan] = $this->context($listing);

        try {
            return $this->calculator->forCustomerPrice($customerPricePaise ?? (int) $listing->selling_price, $box, $gst, $verticalId, $hasPan);
        } catch (DomainException) {
            return null;
        }
    }

    /** The customer price that gives the seller what they want (null without a packed box or a fee schedule) */
    public function priceFor(Listing $listing, int $wantedPaise): ?SettlementPrice
    {
        $box = $this->boxFor($listing->variant);
        if ($box === null) {
            return null;
        }
        [$gst, $verticalId, $hasPan] = $this->context($listing);

        try {
            return $this->calculator->forSettlement($wantedPaise, $box, $gst, $verticalId, $hasPan);
        } catch (DomainException) {
            return null;
        }
    }

    /**
     * After the seller saves a price: remember what they get at it, and log the change.
     */
    public function remember(Listing $listing, int $oldPricePaise, ?int $actorId): void
    {
        $quote = $this->quote($listing);
        $listing->forceFill(['settlement_paise' => $quote?->settlementPaise, 'price_shipping_paise' => $quote?->shippingPaise])->save();

        if ($oldPricePaise !== (int) $listing->selling_price) {
            $this->log($listing, $oldPricePaise, ListingPriceChange::SELLER, $quote, null, $actorId);
        }
    }

    /**
     * Keep the customer price giving the seller what they chose, after fees or courier prices changed. Only once
     * settlement pricing is live; never above the MRP.
     */
    public function refresh(Listing $listing, bool $apply = true): string
    {
        if ($listing->settlement_paise === null) {
            return self::NO_SETTLEMENT;
        }
        $price = $this->priceFor($listing, (int) $listing->settlement_paise);
        if ($price === null) {
            return self::NO_BOX;
        }
        if ($price->customerPricePaise === (int) $listing->selling_price) {
            return self::UNCHANGED;
        }
        if ($price->customerPricePaise > (int) $listing->mrp) {
            return self::ABOVE_MRP;
        }
        if ($apply) {
            $old = (int) $listing->selling_price;
            $listing->forceFill(['selling_price' => $price->customerPricePaise, 'price_shipping_paise' => $price->shippingPaise])->save();
            $this->log($listing, $old, ListingPriceChange::SYSTEM, $price, 'Fees or courier prices changed');
        }

        return self::UPDATED;
    }

    private function log(Listing $listing, int $old, string $source, ?SettlementPrice $price, ?string $note = null, ?int $actorId = null): void
    {
        ListingPriceChange::create([
            'listing_id' => $listing->id,
            'old_price_paise' => $old,
            'new_price_paise' => (int) $listing->selling_price,
            'settlement_paise' => $price?->settlementPaise,
            'shipping_paise' => $price?->shippingPaise,
            'source' => $source,
            'note' => $note,
            'actor_id' => $actorId,
        ]);
    }

    /**
     * @return array{0: float, 1: int|null, 2: bool}
     */
    private function context(Listing $listing): array
    {
        $product = $listing->variant->product;

        return [
            (float) ($product->vertical->gst_rate ?? 18),
            (int) $product->vertical_id,
            ! empty($listing->sellerProfile->pan),
        ];
    }
}
