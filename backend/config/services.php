<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // "Continue with Google" for customers (Socialite). Off until both keys are set. The redirect URI to register in
    // Google Cloud is {APP_URL}/auth/google/callback.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/auth/google/callback'),
        // The "Sign in as ..." popup on store pages for signed-out visitors. Google Cloud must list the site's
        // addresses (https://khilauna.com and https://www.khilauna.com) as Authorised JavaScript origins.
        'one_tap' => (bool) env('GOOGLE_ONE_TAP', true),
    ],

    // Marketing email (docs/prompts/brevo.md). The API key is set on the server only; the webhook secret is part of the
    // unsubscribe webhook address registered in Brevo.
    'brevo' => [
        'api_key' => env('BREVO_API_KEY'),
        'webhook_secret' => env('BREVO_WEBHOOK_SECRET'),
        'base_url' => env('BREVO_API_URL', 'https://api.brevo.com/v3'),
    ],

];
