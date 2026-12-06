<?php

return [
    /*
    | Which maps provider answers address lookups for the apps: "ola" (Ola Maps, Krutrim).
    | Without a key the /geo endpoints answer 503 maps_unavailable and the apps fall back.
    */
    'driver' => env('MAPS_DRIVER', 'ola'),

    'ola' => [
        'key' => env('OLA_MAPS_API_KEY'),
        'base_url' => env('OLA_MAPS_BASE_URL', 'https://api.olamaps.io'),
    ],

    'timeout' => (int) env('MAPS_TIMEOUT', 6),

    // Cached answers save paid calls: a pin's address barely changes, typed searches repeat a lot
    'cache' => [
        'reverse_days' => 30,
        'autocomplete_hours' => 24,
        'place_days' => 30,
    ],

    // Searches only bias towards the customer's point within this radius (metres)
    'bias_radius_m' => 50000,
];
