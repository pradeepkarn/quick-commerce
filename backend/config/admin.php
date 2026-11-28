<?php

return [
    'path' => env('ADMIN_PATH', 'admin'),

    // Support sign-in (docs/prompts/support-sign-in.md): a support session ends after this long without use
    'support_sign_in' => [
        'idle_minutes' => (int) env('SUPPORT_SIGN_IN_IDLE_MINUTES', 120),
    ],
];
