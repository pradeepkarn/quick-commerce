<?php

/*
| Snap to add: the seller photographs a pack and AI fills the product form (docs/prompts/catalogue-templates.md, T6).
| The AI call runs on the server, so the key never reaches the phone. Use Gemini's paid tier: on the free tier Google
| may use the photos to improve its products.
*/

return [
    // Off, or no key: the seller app hides "Snap to add" and the normal form works as before
    'enabled' => (bool) env('PHOTO_READ_ENABLED', false),

    'provider' => env('PHOTO_READ_PROVIDER', 'gemini'),

    // Empty: the provider's default below
    'model' => env('PHOTO_READ_MODEL'),

    // Reads a day: per seller (merchant) and for the whole site
    'daily_limit_per_seller' => (int) env('PHOTO_READ_DAILY_PER_SELLER', 50),
    'daily_limit_site' => (int) env('PHOTO_READ_DAILY_SITE', 1000),

    'max_photos' => 4,

    // Photos read but never turned into a product are deleted after this many days
    'keep_unused_days' => 7,

    // For the spend shown in admin; the provider's bill is the real figure
    'usd_to_inr' => (float) env('PHOTO_READ_USD_TO_INR', 90),

    'providers' => [
        'gemini' => [
            'key' => env('GEMINI_API_KEY'),
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
            'default_model' => 'gemini-3.8-flash',
            'timeout' => 60,
            // USD per 1M tokens (December 2026; Flash's promotional price ends 31 Dec 2026: then 1.50 / 7.50).
            // Thinking tokens are billed as output. A model missing here is logged with no cost.
            'prices' => [
                'gemini-3.8-flash' => ['input' => 0.75, 'output' => 3.75],
            ],
        ],
    ],
];
