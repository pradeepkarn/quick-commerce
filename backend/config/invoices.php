<?php

/*
|--------------------------------------------------------------------------
| GST tax invoices for app orders (App\Orders\Services\AppOrderInvoiceService)
|--------------------------------------------------------------------------
|
| Each seller invoices the customer for its goods (the seller is the supplier). The platform invoices the customer
| for its own fees: delivery, small-cart and handling (sprynt-memory.md, "Customer fees"). The platform's
| registration is OriginItems, the same one on the sellers' fee invoices (config/settlements.php, fee_invoice), so it
| reads the same .env keys. The CA should confirm the SAC codes and the GST rate on the fees.
*/

return [
    'platform' => [
        'legal_name' => env('FEE_INVOICE_LEGAL_NAME', 'ORIGINITEMS'),
        'gstin' => env('FEE_INVOICE_GSTIN', '06DBDPK9901F1ZR'),
        'address' => env('FEE_INVOICE_ADDRESS', 'First Floor, Gali No. 09, House No. 509, Ajay Nagar, Faridabad, Haryana'),
        'state' => env('FEE_INVOICE_STATE', 'Haryana'),
    ],

    // Invoice numbers: {prefix}{financial year}-{00001}, one series per supplier ("SP2627-00001")
    'goods_prefix' => 'SP',
    'fees_prefix' => 'SF',
    // A seller's credit notes for items refunded after delivery, one series per seller ("SPC2627-00001")
    'credit_note_prefix' => 'SPC',

    'fees' => [
        'gst_rate' => (float) env('APP_FEES_GST_RATE', 18),
        'labels' => [
            'delivery_fee' => 'Delivery charges',
            'small_cart_fee' => 'Small cart fee',
            'handling_fee' => 'Handling charges',
        ],
        'sac' => [
            'delivery_fee' => '996812',
            'small_cart_fee' => '998599',
            'handling_fee' => '998599',
        ],
    ],
];
