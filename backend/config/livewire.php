<?php

/*
| Only the settings this app changes; Livewire fills in the rest from its own config file.
*/
return [

    /*
    | The bar at the top while a wire:navigate page loads: the brand coral, which shows on both light and dark pages
    | (Livewire's default light blue was hard to see on the white shop pages).
    */
    'navigate' => [
        'show_progress_bar' => true,
        'progress_bar_color' => '#FE6448',
    ],

    /*
    | Temporary uploads accept up to the photo limit. Each field still checks its own type and size as soon as
    | the file arrives (photos 10 MB).
    */
    'temporary_file_upload' => [
        'disk' => env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK'),
        // A little above the photo limit, so an oversized photo gets the field's own clear message
        'rules' => ['required', 'file', 'max:'.(12 * 1024)],
        'directory' => null,
        'middleware' => null,
        // Files a temporary preview link may show. No SVG: an SVG can carry scripts, and the preview is served
        // from the site's own address (2026-11-10)
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        'max_upload_time' => 5, // minutes
        'cleanup' => true,
    ],

];
