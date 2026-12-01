<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Settlements Module Configuration
    |--------------------------------------------------------------------------
    */

    'timezone' => env('APP_DISPLAY_TIMEZONE', 'Asia/Kolkata'),

    'payout_day' => 'wednesday',

    'return_window_days' => 7,

    // App orders: problems are raised at the door, so a seller's share is released this many days after delivery
    'app_hold_days' => (int) env('SETTLEMENTS_APP_HOLD_DAYS', 1),

    'minimum_payout_amount_paise' => 100000, // ₹1,000.00

    /*
     * Khilauna's monthly GST tax invoice to each seller for its fees (docs/prompts/fee-invoices.md). The supplier is
     * Khilauna's own registration; the CA should confirm the SAC codes.
     */
    'fee_invoice' => [
        'supplier' => [
            'legal_name' => env('FEE_INVOICE_LEGAL_NAME', 'ORIGINITEMS'),
            'gstin' => env('FEE_INVOICE_GSTIN', '06DBDPK9901F1ZR'),
            'address' => env('FEE_INVOICE_ADDRESS', 'First Floor, Gali No. 09, House No. 509, Ajay Nagar, Faridabad, Haryana'),
            'state' => env('FEE_INVOICE_STATE', 'Haryana'),
        ],
        // Document number prefix: KF/{financial year}/{00001}
        'prefix' => 'KF',
        'gst_rate' => 18.0,
        'sac' => [
            'commission' => '998599',
            'closing' => '998599',
            'collection' => '998599',
            'shipping' => '996812',
        ],
    ],
];
