<?php

namespace App\PhoneAuth\Contracts;

use RuntimeException;

/**
 * Sends a login OTP to an Indian mobile number (10 digits, no country code).
 */
interface SmsSender
{
    /**
     * @throws RuntimeException when the provider refuses or cannot be reached
     */
    public function sendOtp(string $phone, string $code): void;

    /**
     * Whether codes really reach phones (false for the log driver).
     */
    public function deliversToPhones(): bool;
}
