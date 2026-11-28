<?php

/*
 * Artisan makers: handmade makers without GST who supply Khilauna (docs/prompts/artisan-makers.md). Off by default:
 * while off, the module adds no pages, menu, listeners or jobs, and the site behaves as before.
 */
return [
    'enabled' => (bool) env('ARTISAN_MAKERS_ENABLED', false),

    // Public sign-ups a visitor's address may send in an hour
    'leads_per_hour' => 5,

    // Photos a maker may send with a sign-up, and each one's size limit in KB
    'max_photos' => 3,
    'photo_max_kb' => 5120,
];
