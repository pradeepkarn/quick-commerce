<?php

return [

    /*
    |--------------------------------------------------------------------------
    | SMS driver for login OTPs
    |--------------------------------------------------------------------------
    |
    | "log" writes the OTP to the Laravel log instead of sending it: for local work and tests. On production the
    | mobile-number login stays hidden until a real driver ("msg91" or "2factor") is set, so customers are never
    | asked for a code that cannot arrive.
    |
    | Indian SMS needs DLT registration (TRAI): the provider's OTP template must be approved for your sender ID.
    |
    */

    // Mobile-number login on/off. Off until you have an SMS plan; customers then sign in with email (or Google).
    'enabled' => (bool) env('SMS_LOGIN_ENABLED', false),

    'driver' => env('SMS_DRIVER', 'log'),

    // Digits in the code and how long it stays valid
    'otp_length' => 6,
    'otp_ttl_minutes' => (int) env('SMS_OTP_TTL_MINUTES', 5),

    // Seconds before the same number can ask for another code
    'resend_after_seconds' => 30,

    // Wrong guesses allowed for one code before it is thrown away
    'max_attempts' => 5,

    // Codes sent per hour, per number and per IP address (stops a bot running up the SMS bill)
    'max_sends_per_number_per_hour' => 5,
    'max_sends_per_ip_per_hour' => 15,

    'msg91' => [
        // MSG91 OTP API (control.msg91.com/api/v5/otp): auth key and the DLT-approved OTP template's id
        'auth_key' => env('MSG91_AUTH_KEY'),
        'template_id' => env('MSG91_OTP_TEMPLATE_ID'),
    ],

    '2factor' => [
        // 2Factor.in (2factor.in/API/V1/{key}/SMS/{phone}/{otp}/{template}): API key and the OTP template name
        'api_key' => env('TWOFACTOR_API_KEY'),
        'template' => env('TWOFACTOR_OTP_TEMPLATE', 'OTP1'),
    ],

];
