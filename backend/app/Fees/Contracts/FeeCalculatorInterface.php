<?php

namespace App\Fees\Contracts;

use App\Fees\DTOs\FeeBreakdownDto;
use App\Fees\DTOs\FeeQuoteInput;
use DateTimeInterface;

interface FeeCalculatorInterface
{
    /**
     * Calculate standalone fee quotation for a single item/listing.
     */
    public function quote(FeeQuoteInput $input): FeeBreakdownDto;

    /**
     * The fees on the seller's part of a price when the seller pays no shipping (settlement pricing,
     * docs/prompts/settlement-pricing.md): commission, closing and collection fees, GST on them, TCS and TDS.
     */
    public function quoteWithoutShipping(FeeQuoteInput $input): FeeBreakdownDto;

    /**
     * Khilauna's shipping rate for a parcel of this charged weight, GST included (paise): what a seller pays, and the
     * shipping built into prices under settlement pricing. The same in every zone when the schedule is set flat;
     * otherwise the national rate. Couriers' own costs are internal and never shown to sellers.
     */
    public function shippingRateWithGst(int $chargeableGrams, ?DateTimeInterface $date = null): int;

    /**
     * Calculate fees for a seller package containing one or more items.
     * Shipping fee is calculated once on package total weight and allocated by weight share.
     *
     * @param  array<int, FeeQuoteInput>  $items
     * @return array<int, FeeBreakdownDto>
     */
    public function calculateForSellerPackage(
        array $items,
        string $pickupState,
        ?string $pickupPincode,
        ?string $deliveryState,
        ?string $deliveryPincode,
        string $paymentMethod,
        bool $sellerHasPan,
        DateTimeInterface $effectiveDate,
    ): array;
}
