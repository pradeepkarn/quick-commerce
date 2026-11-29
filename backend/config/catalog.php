<?php

return [

    /*
    | The home page markets the shop's acrylic LED lamps (docs/prompts/home-lamps.md): a lamp intro, collections and
    | rows drawn from every product on sale. false brings back the general home page.
    */
    'home_focus' => (bool) env('HOME_FOCUS_LAMPS', true),

    /*
    | "Sell on Khilauna" (/sell). Kept for signed-in admins only until the seller policy is written; true opens it to
    | everyone and points the footer and home page links to it, and lists it in the sitemap and llms.txt.
    */
    'sell_page_public' => (bool) env('SELL_PAGE_PUBLIC', false),

    /*
    | From this date (Y-m-d, in the display timezone) a listing can only be sold once its seller has declared the
    | product (App\Catalog\Services\DeclarationService). Blank means existing listings keep selling while sellers
    | are reminded in My Products. New active listings need a declaration either way.
    */
    'declarations_required_from' => env('CATALOG_DECLARATIONS_REQUIRED_FROM'),

    /*
    | Most one customer may buy of one size in one order when the listing sets no limit of its own
    | (docs/prompts/product-form.md in the Sprynt root).
    */
    'max_per_order_default' => (int) env('CATALOG_MAX_PER_ORDER_DEFAULT', 8),

    /*
    | Product videos (docs/prompts/product-videos.md). ffmpeg and ffprobe convert each upload into a small MP4 with a
    | poster picture. Without them, uploads fail with a clear message and nothing else is affected.
    */
    'videos' => [
        'ffmpeg' => env('FFMPEG_PATH', 'ffmpeg'),
        'ffprobe' => env('FFPROBE_PATH', 'ffprobe'),
        'max_upload_mb' => (int) env('PRODUCT_VIDEO_MAX_MB', 100),
        'max_seconds' => (int) env('PRODUCT_VIDEO_MAX_SECONDS', 60),
        'max_height' => 720,
        'disk' => 'public',
        // Blank uses the default queue (fine for tests and a PC); the server sets database_videos
        'queue_connection' => env('PRODUCT_VIDEO_QUEUE_CONNECTION'),
    ],

];
