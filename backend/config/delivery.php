<?php

return [
    /*
     * Shadowfax Hyperlocal. Stores in Shadowfax mode hand packed orders to it and their jobs stay out of both rider
     * queues. "simulate" creates a local tracking ID (no API call); "live" needs a real adapter with credentials and
     * is refused until one exists. Disabled: Shadowfax orders wait for the admin team, still out of the rider queues.
     */
    'shadowfax' => [
        'enabled' => (bool) env('SHADOWFAX_ENABLED', false),
        'mode' => env('SHADOWFAX_MODE', 'simulate'),
    ],
];
