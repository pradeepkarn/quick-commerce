<?php

use App\Shipping\Services\EkartRateSource;

return [
    /*
    |--------------------------------------------------------------------------
    | Default Shipping Carrier Driver
    |--------------------------------------------------------------------------
    |
    | Supported: 'ekart', 'shiprocket', 'manual', 'fake'. With Ekart accounts configured (see ekart_accounts),
    | 'ekart' books each package on the cheapest account.
    |
    */

    'default' => env('SHIPPING_CARRIER_DEFAULT', 'ekart'),

    /*
    |--------------------------------------------------------------------------
    | Safe Mode
    |--------------------------------------------------------------------------
    |
    | When enabled, real API calls that create packages/shipments on Ekart's
    | production endpoint are blocked to prevent accidental real orders.
    | Must be explicitly set to false to allow live API shipment creation.
    |
    */

    'safe_mode' => (bool) env('SHIPPING_SAFE_MODE', true),

    /*
    |--------------------------------------------------------------------------
    | Who Books the Courier
    |--------------------------------------------------------------------------
    |
    | false (default): a seller's "Ready to ship" only records the box; admin staff compare what each courier
    | account would charge and book it (Admin → Shipments). Sellers never call a courier API: no booking,
    | cancelling a booked package, warehouse registration or label fetching.
    | true: sellers book the cheapest account themselves on "Ready to ship", as before.
    |
    */

    'seller_direct_booking' => (bool) env('SHIPPING_SELLER_DIRECT_BOOKING', false),

    /*
    |--------------------------------------------------------------------------
    | Fake Carrier Simulation
    |--------------------------------------------------------------------------
    | When enabled, allows admin to advance shipments through simulated statuses.
    | Defaults to false in production/normal environments; enable locally via .env.
    |
    */

    'fake_simulation_enabled' => (bool) env('SHIPPING_FAKE_SIMULATION_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Serviceability Cache TTL
    |--------------------------------------------------------------------------
    |
    | Duration (in hours) to cache pincode serviceability results.
    |
    */

    'serviceability_cache_ttl_hours' => 4,

    /*
    |--------------------------------------------------------------------------
    | Hard Limits
    |--------------------------------------------------------------------------
    |
    | Maximum allowed Cash on Delivery (COD) amount in INR per package.
    | Ekart hard limit: ₹49,999.
    |
    */

    'cod_max_limit_inr' => 49999,

    /*
    |--------------------------------------------------------------------------
    | SSL Verification & CA Certificate Bundle
    |--------------------------------------------------------------------------
    |
    | Used for cURL/OpenSSL peer certificate verification on Windows or custom setups.
    | Set SHIPPING_SSL_VERIFY=false in .env to disable SSL verification in local development.
    |
    */

    'ssl_verify' => env('SHIPPING_SSL_VERIFY', true),
    'ca_bundle_path' => env('SHIPPING_CA_BUNDLE_PATH', null),

    /*
    |--------------------------------------------------------------------------
    | Volumetric Divisor
    |--------------------------------------------------------------------------
    |
    | Standard divisor for volumetric weight: (L * W * H in cm) / 5000 = kg.
    |
    */

    'volumetric_divisor' => 5000,

    /*
    |--------------------------------------------------------------------------
    | Box Estimates (docs/prompts/settlement-pricing.md)
    |--------------------------------------------------------------------------
    |
    | Couriers whose price lists the box estimate compares (App\Shipping\Contracts\ShippingRateSourceInterface),
    | and the GST added to courier prices. Add a quick-delivery partner's class here.
    |
    */

    'rate_sources' => [
        EkartRateSource::class,
    ],

    'gst_percent' => 18,

    /*
    |--------------------------------------------------------------------------
    | Ekart Carrier Settings
    |--------------------------------------------------------------------------
    |
    | Credentials and configuration for Ekart Logistics API.
    |
    */

    'ekart' => [
        'base_url' => env('EKART_BASE_URL', 'https://app.elite.ekartlogistics.in'),
        // Reverse pickups with quality check (qc_shipment) need enablement on the Ekart account
        'reverse_qc' => (bool) env('EKART_REVERSE_QC', false),
        'client_id' => env('EKART_CLIENT_ID', ''),
        'username' => env('EKART_USERNAME', ''),
        'password' => env('EKART_PASSWORD', ''),
        'service' => env('EKART_SERVICE', 'SURFACE'), // SURFACE or EXPRESS
        // Ekart requires a consignee alternate phone that differs from the main one; used when the customer gave none
        'alternate_phone' => env('EKART_ALTERNATE_PHONE', ''),
        'webhook_secret' => env('EKART_WEBHOOK_SECRET', ''),
        'webhook_header' => env('EKART_WEBHOOK_HEADER', null),
        'webhook_algorithm' => env('EKART_WEBHOOK_ALGO', null),
        'timeout_seconds' => (int) env('EKART_TIMEOUT_SECONDS', 15),
        'retry_attempts' => (int) env('EKART_RETRY_ATTEMPTS', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ekart Accounts (several logins, cheapest one books each package)
    |--------------------------------------------------------------------------
    |
    | Each account is its own Ekart login with its own price plan. When the carrier is 'ekart' and at least
    | one account below has a client ID, every new package is booked on the account that costs least for
    | its chargeable weight (the larger of actual and volumetric weight), delivery zone and payment mode.
    | Shipments remember their account (provider 'ekart:flat', 'ekart:tiered'), so tracking, labels,
    | cancellations and returns always go to the account that booked them.
    |
    | EKART_ACCOUNT_MODE: 'cheapest' (default) or an account key ('flat', 'tiered') to book everything on it.
    | An account with an empty client ID is switched off for new packages.
    |
    | Prices are in paise, before GST (GST is the same 18% on every plan, so it never changes the choice).
    |
    */

    'ekart_account_mode' => env('EKART_ACCOUNT_MODE', 'cheapest'),

    // Expected share of packages returned to origin (RTO); RTO on a plan with 'rto' => 'forward' costs the forward charge again
    'expected_rto_percent' => [
        'prepaid' => (float) env('SHIPPING_EXPECTED_RTO_PERCENT_PREPAID', 0),
        'cod' => (float) env('SHIPPING_EXPECTED_RTO_PERCENT_COD', 0),
    ],

    'ekart_accounts' => [
        // Flat plan: ₹90 up to 2 kg anywhere in India, ₹35 per additional kg, no COD or RTO charge
        'flat' => [
            'label' => 'Ekart Flat',
            'client_id' => env('EKART_FLAT_CLIENT_ID', ''),
            'username' => env('EKART_FLAT_USERNAME', ''),
            'password' => env('EKART_FLAT_PASSWORD', ''),
            'webhook_secret' => env('EKART_FLAT_WEBHOOK_SECRET', ''),
            'pricing' => [
                'type' => 'flat',
                'base_paise' => 9000,
                'base_up_to_grams' => 2000,
                'extra_paise' => 3500,
                'extra_step_grams' => 1000,
                'cod_fixed_paise' => 0,
                'cod_percent' => 0,
                'rto' => 'free',
            ],
        ],

        // Tiered plan: by zone, first 500 g then each additional 500 g; COD ₹30 or 2%, RTO same as forward
        'tiered' => [
            'label' => 'Ekart Tiered',
            'client_id' => env('EKART_TIERED_CLIENT_ID', ''),
            'username' => env('EKART_TIERED_USERNAME', ''),
            'password' => env('EKART_TIERED_PASSWORD', ''),
            'webhook_secret' => env('EKART_TIERED_WEBHOOK_SECRET', ''),
            'pricing' => [
                'type' => 'zonal',
                'first_grams' => 500,
                'step_grams' => 500,
                // zone => [first 500 g, each additional 500 g]
                'zones' => [
                    'local' => [2800, 2500],
                    'zonal' => [3000, 2900],
                    'metro' => [4300, 3800],
                    'roi' => [4900, 4700],
                    'ne_jk' => [7100, 6400],
                ],
                'cod_fixed_paise' => 3000,
                'cod_percent' => 2,
                'rto' => 'forward',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Shiprocket Carrier Settings
    |--------------------------------------------------------------------------
    |
    | Credentials, courier selection, and configuration for Shiprocket API.
    |
    */

    'shiprocket' => [
        'base_url' => env('SHIPROCKET_BASE_URL', 'https://apiv2.shiprocket.in/v1/external'),
        'email' => env('SHIPROCKET_EMAIL', ''),
        'password' => env('SHIPROCKET_PASSWORD', ''),
        'webhook_token' => env('SHIPROCKET_WEBHOOK_TOKEN', ''),
        // Return orders require a pickup_email: the customer's account email is used; this contact only when it is missing
        'return_contact_email' => env('SHIPROCKET_RETURN_CONTACT_EMAIL', env('MAIL_FROM_ADDRESS', 'support@example.com')),
        'courier_selection_rule' => env('SHIPROCKET_COURIER_SELECTION', 'recommended'), // 'recommended', 'cheapest', 'fastest', 'specific'
        'specific_courier_id' => env('SHIPROCKET_SPECIFIC_COURIER_ID', null),
        'timeout_seconds' => (int) env('SHIPROCKET_TIMEOUT_SECONDS', 15),
        'retry_attempts' => (int) env('SHIPROCKET_RETRY_ATTEMPTS', 3),
    ],
];
