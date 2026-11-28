<?php

namespace App\PhoneAuth\Drivers;

use App\PhoneAuth\Contracts\SmsSender;
use Illuminate\Support\Facades\Log;

/**
 * Writes the OTP to the Laravel log instead of sending it (local work and tests).
 */
class LogSmsSender implements SmsSender
{
    public function sendOtp(string $phone, string $code): void
    {
        Log::info("Login OTP for {$phone}: {$code}");
    }

    public function deliversToPhones(): bool
    {
        return false;
    }
}
