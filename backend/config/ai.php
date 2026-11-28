<?php

return [

    /*
    |--------------------------------------------------------------------------
    | AI help for sellers (product photos -> title, description, category)
    |--------------------------------------------------------------------------
    |
    | One provider for the whole site, picked here: "claude", "openai", "gemini" or "none". With "none" or no key the
    | AI buttons stay hidden and sellers type everything themselves. On top of that, an admin switches AI on per
    | seller (Admin -> Sellers -> a seller), so nobody gets it by default.
    |
    | The product photos (shrunk copies) are sent to the chosen provider with each request.
    |
    */

    'provider' => env('AI_PROVIDER', 'none'),

    'api_key' => env('AI_API_KEY'),

    // Blank uses the provider's default below
    'model' => env('AI_MODEL'),

    'default_models' => [
        'claude' => 'claude-opus-5-5',
        'openai' => 'gpt-4.1-mini',
        'gemini' => 'gemini-4-argon',
    ],

    // Seconds to wait for the provider before telling the seller to fill the form in themselves
    'timeout' => (int) env('AI_TIMEOUT', 45),

    // Writing a product from its photos runs as a background job, so a slow answer cannot time out the page; the
    // seller sees a progress bar meanwhile. Seconds to wait for the provider there:
    'background_timeout' => (int) env('AI_BACKGROUND_TIMEOUT', 150),

    // Queue connection and queue for that job. Blank connection runs it at once inside the request (a PC, tests).
    // The server uses database_videos (its worker allows long jobs) with the "ai" queue, ahead of videos.
    'queue_connection' => env('AI_QUEUE_CONNECTION'),
    'queue' => env('AI_QUEUE', 'ai'),

    // Photos sent per request, main photo first, each shrunk to fit this many pixels on its longest side
    'max_images' => 3,
    'image_max_px' => 1024,

    // AI writes a seller may use per day (India time) unless their admin page sets their own number
    'daily_limit_default' => (int) env('AI_DAILY_LIMIT_DEFAULT', 20),

    // AI writes for one product, so a seller cannot keep pressing "rewrite"
    'per_product_limit' => (int) env('AI_PER_PRODUCT_LIMIT', 3),

    // AI blog drafts each member of staff with the blog.ai permission may write per day
    'staff_daily_limit' => (int) env('AI_STAFF_DAILY_LIMIT', 30),

    // Everyone together (sellers and staff) per day: a ceiling on the bill if something goes wrong
    'daily_limit_total' => (int) env('AI_DAILY_LIMIT_TOTAL', 500),

];
