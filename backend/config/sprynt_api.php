<?php

$brandPath = dirname(__DIR__, 2).'/packages/brand/brand.json';
$brand = is_file($brandPath)
    ? json_decode((string) file_get_contents($brandPath), true)
    : null;
$brand = is_array($brand) ? $brand : [];

return [
    'brand' => [
        'name' => $brand['name'] ?? env('APP_NAME', 'WaahShop'),
        'tagline' => $brand['tagline'] ?? 'At your door in minutes',
        'support_phone' => env('CUSTOMER_SUPPORT_PHONE', ''),
        'support_email' => env('CUSTOMER_SUPPORT_EMAIL', env('MAIL_FROM_ADDRESS', '')),
    ],

    'versions' => [
        'minimum' => env('CUSTOMER_APP_MIN_VERSION', '0.1.0'),
        'latest' => env('CUSTOMER_APP_LATEST_VERSION', '0.1.0'),
    ],

    'tokens' => [
        'ttl_days' => (int) env('CUSTOMER_API_TOKEN_TTL_DAYS', 90),
    ],

    'delivery_speed_kmh' => (float) env('CUSTOMER_DELIVERY_SPEED_KMH', 20),

    'features' => [
        'cod' => (bool) env('CUSTOMER_API_COD_ENABLED', true),
        'tipping' => (bool) env('CUSTOMER_API_TIPPING_ENABLED', true),
        'coupons' => (bool) env('CUSTOMER_API_COUPONS_ENABLED', env('COUPONS_ENABLED', false)),
        'guest_browsing' => (bool) env('CUSTOMER_API_GUEST_BROWSING_ENABLED', true),
    ],

    'legal' => [
        'terms_url' => env('CUSTOMER_TERMS_URL'),
        'privacy_url' => env('CUSTOMER_PRIVACY_URL'),
        'refunds_url' => env('CUSTOMER_REFUNDS_URL'),
    ],
];
