<?php

namespace App\Pricing;

use App\Shipping\DTOs\BoxShippingEstimateDto;

/**
 * One price, read both ways (docs/prompts/settlement-pricing.md). Money in paise.
 *
 * One invoice: the seller sells at the customer price (shipping included) and pays Khilauna's flat shipping fee.
 *   you get = price − Khilauna fees − shipping fee − taxes
 */
final readonly class SettlementPrice
{
    public function __construct(
        /** What the customer pays, delivery included */
        public int $customerPricePaise,
        /** Khilauna's flat shipping fee charged to the seller (before GST; its GST is in taxes) */
        public int $shippingPaise,
        /** The seller's sale: the whole customer price, on one invoice */
        public int $sellerPricePaise,
        /** Commission, closing and collection fees */
        public int $feesPaise,
        /** GST on those fees, TCS and TDS */
        public int $taxesPaise,
        /** Paid to the seller's bank: price − fees − shipping fee − taxes */
        public int $settlementPaise,
        /** GST on fees and TCS, claimable back by the seller */
        public int $gstCreditPaise,
        /** TDS, claimable against income tax */
        public int $tdsCreditPaise,
        public BoxShippingEstimateDto $box,
    ) {}
}
