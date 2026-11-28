<?php

use App\Payments\Gateways\CashOnDeliveryGateway;
use App\Payments\Gateways\RazorpayGateway;

return [

    /*
    |--------------------------------------------------------------------------
    | Payment gateway drivers
    |--------------------------------------------------------------------------
    |
    | Code => driver class. A new gateway is one driver class implementing
    | App\Payments\Contracts\PaymentGatewayInterface, an entry here and its
    | keys below. Which methods customers see is set in admin (Payment Settings).
    |
    */

    'drivers' => [
        'cod' => CashOnDeliveryGateway::class,
        'razorpay' => RazorpayGateway::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Gateway keys
    |--------------------------------------------------------------------------
    |
    | Keys live only in .env, never in the database or admin. Admin picks test
    | or live mode; live mode is allowed only when APP_ENV=production.
    |
    */

    'gateways' => [
        'razorpay' => [
            'test' => [
                'key_id' => env('RAZORPAY_TEST_KEY_ID'),
                'key_secret' => env('RAZORPAY_TEST_KEY_SECRET'),
            ],
            'live' => [
                'key_id' => env('RAZORPAY_LIVE_KEY_ID'),
                'key_secret' => env('RAZORPAY_LIVE_KEY_SECRET'),
            ],
            'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
        ],
    ],

];
