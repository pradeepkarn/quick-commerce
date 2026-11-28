<?php

namespace App\PhoneAuth\Drivers;

use App\PhoneAuth\Contracts\SmsSender;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * 2Factor.in's SMS OTP API. We generate and check the code ourselves; 2Factor delivers it through the named
 * DLT-approved template.
 */
class TwoFactorSmsSender implements SmsSender
{
    public const BASE_URL = 'https://2factor.in/API/V1';

    public function __construct(
        protected string $apiKey,
        protected string $template,
    ) {}

    public function sendOtp(string $phone, string $code): void
    {
        $url = self::BASE_URL.'/'.rawurlencode($this->apiKey).'/SMS/91'.$phone.'/'.$code.'/'.rawurlencode($this->template);

        try {
            $response = Http::timeout(10)->acceptJson()->get($url);
        } catch (Throwable $e) {
            throw new RuntimeException('2Factor could not be reached: '.$e->getMessage(), previous: $e);
        }

        if (! $response->successful() || $response->json('Status') !== 'Success') {
            throw new RuntimeException('2Factor refused the OTP: '.($response->json('Details') ?? $response->status()));
        }
    }

    public function deliversToPhones(): bool
    {
        return true;
    }
}
