<?php

namespace App\PhoneAuth\Drivers;

use App\PhoneAuth\Contracts\SmsSender;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * MSG91's OTP API. We generate and check the code ourselves and only ask MSG91 to deliver it through the
 * DLT-approved template (which must contain the ##OTP## variable).
 */
class Msg91SmsSender implements SmsSender
{
    public const ENDPOINT = 'https://control.msg91.com/api/v5/otp';

    public function __construct(
        protected string $authKey,
        protected string $templateId,
    ) {}

    public function sendOtp(string $phone, string $code): void
    {
        try {
            $response = Http::timeout(10)
                ->withHeaders(['authkey' => $this->authKey])
                ->acceptJson()
                ->post(self::ENDPOINT.'?'.http_build_query([
                    'template_id' => $this->templateId,
                    'mobile' => '91'.$phone,
                    'otp' => $code,
                ]));
        } catch (Throwable $e) {
            throw new RuntimeException('MSG91 could not be reached: '.$e->getMessage(), previous: $e);
        }

        if (! $response->successful() || $response->json('type') === 'error') {
            throw new RuntimeException('MSG91 refused the OTP: '.($response->json('message') ?? $response->status()));
        }
    }

    public function deliversToPhones(): bool
    {
        return true;
    }
}
