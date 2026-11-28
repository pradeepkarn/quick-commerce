<?php

namespace App\Pricing;

use App\Fees\Contracts\FeeCalculatorInterface;
use App\Fees\DTOs\FeeBreakdownDto;
use App\Fees\DTOs\FeeQuoteInput;
use App\Shipping\Contracts\BoxShippingEstimatorInterface;
use App\Shipping\DTOs\BoxShippingEstimateDto;

/**
 * Settlement pricing (docs/prompts/settlement-pricing.md): the seller says what they want in the bank and the price
 * the customer pays follows, with free delivery.
 *
 * One invoice (owner, 2026-11-24): the seller invoices the customer for the whole price, shipping included. Khilauna
 * charges the seller its flat shipping fee (Fee Schedule shipping slabs, by the box's charged weight, the same in every
 * zone) with the other fees. Which courier ships, and what it costs, is internal.
 *
 *   you get = price − commission − closing − collection − shipping fee − GST on those fees − TCS − TDS
 *
 * Fees are worked out for cash on delivery and online, and the one that leaves the seller less is used, so "you get"
 * is never less than shown. The price is always whole rupees.
 */
class SettlementPriceCalculator
{
    public function __construct(
        private readonly FeeCalculatorInterface $fees,
        private readonly BoxShippingEstimatorInterface $boxes,
    ) {}

    public function box(int $lengthCm, int $widthCm, int $heightCm, int $weightGrams): BoxShippingEstimateDto
    {
        return $this->boxes->estimate($lengthCm, $widthCm, $heightCm, $weightGrams);
    }

    /** Khilauna's flat shipping fee for this box, GST included (the seller claims the GST back). */
    public function shippingFor(BoxShippingEstimateDto $box): int
    {
        return $this->fees->shippingRateWithGst($box->chargeableGrams);
    }

    /** From the price the customer sees to what the seller gets. */
    public function forCustomerPrice(int $customerPricePaise, BoxShippingEstimateDto $box, float $gstRate, ?int $verticalId = null, bool $hasPan = true): SettlementPrice
    {
        return $this->build(max(0, $customerPricePaise), $box, $gstRate, $verticalId, $hasPan);
    }

    /** From what the seller wants in the bank to the price the customer sees (whole rupees, the lowest that gives it). */
    public function forSettlement(int $wantedPaise, BoxShippingEstimateDto $box, float $gstRate, ?int $verticalId = null, bool $hasPan = true): SettlementPrice
    {
        $wanted = max(100, $wantedPaise);

        $low = intdiv($wanted, 100);
        $high = max($low + 1, intdiv($wanted * 3, 100) + 1000);
        while ($this->settlementAt($high * 100, $box, $gstRate, $verticalId, $hasPan) < $wanted) {
            $high *= 2;
        }
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if ($this->settlementAt($mid * 100, $box, $gstRate, $verticalId, $hasPan) >= $wanted) {
                $high = $mid;
            } else {
                $low = $mid + 1;
            }
        }

        return $this->build($high * 100, $box, $gstRate, $verticalId, $hasPan);
    }

    private function settlementAt(int $pricePaise, BoxShippingEstimateDto $box, float $gstRate, ?int $verticalId, bool $hasPan): int
    {
        return (int) $this->worstFees($pricePaise, $box, $gstRate, $verticalId, $hasPan)->netPayout->getPaise();
    }

    private function build(int $pricePaise, BoxShippingEstimateDto $box, float $gstRate, ?int $verticalId, bool $hasPan): SettlementPrice
    {
        $f = $this->worstFees($pricePaise, $box, $gstRate, $verticalId, $hasPan);
        $fees = $f->commission->getPaise() + $f->closingFee->getPaise() + $f->collectionFee->getPaise();
        $taxes = $f->gstOnFees->getPaise() + $f->tcs->getPaise() + $f->tds->getPaise();

        return new SettlementPrice(
            customerPricePaise: $pricePaise,
            shippingPaise: $f->shippingFee->getPaise(),
            sellerPricePaise: $pricePaise,
            feesPaise: $fees,
            taxesPaise: $taxes,
            settlementPaise: (int) $f->netPayout->getPaise(),
            gstCreditPaise: $f->gstOnFees->getPaise() + $f->tcs->getPaise(),
            tdsCreditPaise: $f->tds->getPaise(),
            box: $box,
        );
    }

    /** All the seller's fees on this price, shipping fee included: cash on delivery or online, whichever leaves less. */
    private function worstFees(int $pricePaise, BoxShippingEstimateDto $box, float $gstRate, ?int $verticalId, bool $hasPan): FeeBreakdownDto
    {
        $worst = null;
        foreach (['cash_on_delivery', 'online'] as $method) {
            $quote = $this->fees->quote(new FeeQuoteInput(
                pricePaise: max(0, $pricePaise),
                productGstRate: $gstRate,
                verticalId: $verticalId,
                weightGrams: $box->chargeableGrams,
                paymentMethod: $method,
                sellerHasPan: $hasPan,
            ));
            if ($worst === null || $quote->netPayout->getPaise() < $worst->netPayout->getPaise()) {
                $worst = $quote;
            }
        }

        return $worst;
    }
}
