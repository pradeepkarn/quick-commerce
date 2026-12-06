<?php

/*
| Merchant subscription billing (docs/prompts/saas-billing.md). Plans, trial and grace are edited in admin; these are
| the tax and Razorpay details that stay with the code. The CA should confirm the SAC.
*/

return [
    'gst_rate' => (float) env('BILLING_GST_RATE', 18),
    // Sources differ between 998314, 998315 and 997331 for SaaS subscriptions: 998315 until the CA confirms
    'sac' => env('BILLING_SAC', '998315'),
    // Invoice numbers {prefix}{financial year}-{00001} ("SB2627-00001"), one series
    'invoice_prefix' => 'SB',
    // Razorpay subscription length in monthly charges (it renews by creating a new one later)
    'razorpay_total_count' => 120,
];
