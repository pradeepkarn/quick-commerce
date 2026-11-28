<?php

/*
 * Settlement pricing (docs/prompts/settlement-pricing.md): the seller says what they want in the bank, the customer
 * price adds Khilauna's fees and the shipping, and delivery is free.
 */
return [
    // Sellers see the settlement calculator (F1 shows numbers only; prices and payouts change only from F2/F4)
    'enabled' => (bool) env('PRICING_SETTLEMENT_ENABLED', false),

    // Settlement pricing in force (F4): customer prices follow each listing's "you get", sellers pay no shipping.
    // Until then sellers see the calculator as a preview and orders follow today's Fee Schedule.
    'live' => (bool) env('PRICING_SETTLEMENT_LIVE', false),
];
