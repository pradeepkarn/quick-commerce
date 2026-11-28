<?php

namespace App\Fees\Support;

use App\Fees\Contracts\FeeCalculatorInterface;
use App\Fees\DTOs\FeeBreakdownDto;
use App\Fees\DTOs\FeeQuoteInput;
use App\Orders\DTOs\OrderItemFeeContextDto;

/**
 * The fees of one seller package's items. Items priced with Khilauna's shipping built in (settlement pricing,
 * docs/prompts/settlement-pricing.md) are charged on the seller's part with no shipping fee; the others share the
 * package's shipping fee by weight, as before.
 */
final class PackageFees
{
    /**
     * @param  list<OrderItemFeeContextDto>  $items  one seller package
     * @return array<int, FeeBreakdownDto> in the same order as $items
     */
    public static function calculate(FeeCalculatorInterface $calculator, array $items): array
    {
        if ($items === []) {
            return [];
        }
        $first = $items[0];

        $breakdowns = [];
        $packageIdx = [];
        $packageInputs = [];
        foreach ($items as $idx => $item) {
            $input = new FeeQuoteInput(
                pricePaise: $item->unitPricePaise,
                productGstRate: $item->gstRate,
                verticalId: $item->verticalId,
                weightGrams: $item->weightGrams(),
                sellerPickupState: $item->sellerPickupState,
                sellerPickupPincode: $item->sellerPickupPincode,
                deliveryState: $item->deliveryState,
                deliveryPincode: $item->deliveryPincode,
                paymentMethod: $item->paymentMethod,
                sellerHasPan: $item->sellerHasPan,
                effectiveDate: $item->placedAt,
                qty: $item->qty,
            );
            if ($item->sellerPaysShipping()) {
                $packageIdx[] = $idx;
                $packageInputs[] = $input;
            } else {
                $breakdowns[$idx] = $calculator->quoteWithoutShipping($input);
            }
        }

        if ($packageInputs !== []) {
            $shared = $calculator->calculateForSellerPackage(
                items: $packageInputs,
                pickupState: (string) $first->sellerPickupState,
                pickupPincode: $first->sellerPickupPincode,
                deliveryState: $first->deliveryState,
                deliveryPincode: $first->deliveryPincode,
                paymentMethod: $first->paymentMethod,
                sellerHasPan: $first->sellerHasPan,
                effectiveDate: $first->placedAt,
            );
            foreach ($packageIdx as $k => $idx) {
                $breakdowns[$idx] = $shared[$k];
            }
        }

        ksort($breakdowns);

        return $breakdowns;
    }
}
