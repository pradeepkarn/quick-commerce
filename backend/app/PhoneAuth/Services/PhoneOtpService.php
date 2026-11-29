<?php

namespace App\PhoneAuth\Services;

use App\PhoneAuth\Contracts\SmsSender;
use App\PhoneAuth\Exceptions\OtpThrottledException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * One-time codes for mobile-number login. A code lives in the cache as a keyed hash (never in plain text), expires
 * after a few minutes, and dies after a few wrong guesses. Sending is limited per number and per IP address.
 */
class PhoneOtpService
{
    public function __construct(
        protected SmsSender $sender
    ) {}

    /**
     * Whether mobile-number login is offered: switched on (SMS_LOGIN_ENABLED), and on production only once a real
     * SMS driver is set.
     */
    public function enabled(): bool
    {
        return (bool) config('sms.enabled') && ($this->sender->deliversToPhones() || ! app()->isProduction());
    }

    /**
     * A 10-digit Indian mobile number from what a customer typed ("+91 98765-43210", "098765 43210"), or null.
     */
    public static function normalize(?string $input): ?string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $input);

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return preg_match('/^[6-9]\d{9}$/', $digits) ? $digits : null;
    }

    /**
     * Send a new code, replacing any earlier one for the number.
     *
     * @throws OtpThrottledException
     * @throws RuntimeException when the SMS provider fails
     */
    public function send(string $phone, ?string $ip = null): void
    {
        $this->throttle("otp:resend:{$phone}", 1, (int) config('sms.resend_after_seconds'), 'Please wait :seconds seconds before asking for another code.');
        $this->throttle("otp:hour:{$phone}", (int) config('sms.max_sends_per_number_per_hour'), 3600, 'Too many codes for this number. Try again in :minutes minutes.');
        if ($ip !== null) {
            $this->throttle("otp:ip:{$ip}", (int) config('sms.max_sends_per_ip_per_hour'), 3600, 'Too many codes requested. Try again in :minutes minutes.');
        }

        $length = (int) config('sms.otp_length');
        $code = app()->isLocal() && config('sms.driver') === 'log'
            ? substr('1234567890', 0, $length)
            : str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes((int) config('sms.otp_ttl_minutes'));

        Cache::put($this->cacheKey($phone), ['hash' => $this->hash($phone, $code), 'attempts' => 0, 'expires_at' => $expiresAt->getTimestamp()], $expiresAt);

        try {
            $this->sender->sendOtp($phone, $code);
        } catch (RuntimeException $e) {
            Cache::forget($this->cacheKey($phone));
            report($e);

            throw new RuntimeException('We could not send the code right now. Please try again in a minute.', previous: $e);
        }
    }

    /**
     * Check a code. A right code is used up; wrong guesses count against it.
     */
    public function verify(string $phone, string $code): bool
    {
        $key = $this->cacheKey($phone);
        $entry = Cache::get($key);

        if (! is_array($entry) || $entry['expires_at'] < now()->getTimestamp()) {
            return false;
        }

        if (hash_equals($entry['hash'], $this->hash($phone, trim($code)))) {
            Cache::forget($key);

            return true;
        }

        $entry['attempts']++;
        if ($entry['attempts'] >= (int) config('sms.max_attempts')) {
            Cache::forget($key);
        } else {
            Cache::put($key, $entry, now()->setTimestamp($entry['expires_at']));
        }

        return false;
    }

    /**
     * Whether a code is waiting for this number (sent, not yet used, expired or guessed out).
     */
    public function hasPendingCode(string $phone): bool
    {
        $entry = Cache::get($this->cacheKey($phone));

        return is_array($entry) && $entry['expires_at'] >= now()->getTimestamp();
    }

    public function secondsUntilResend(string $phone): int
    {
        return RateLimiter::availableIn("otp:resend:{$phone}") * (int) RateLimiter::tooManyAttempts("otp:resend:{$phone}", 1);
    }

    /**
     * @throws OtpThrottledException
     */
    protected function throttle(string $key, int $max, int $decaySeconds, string $message): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            $seconds = RateLimiter::availableIn($key);

            throw new OtpThrottledException($seconds, strtr($message, [':seconds' => $seconds, ':minutes' => (string) max(1, (int) ceil($seconds / 60))]));
        }

        RateLimiter::hit($key, $decaySeconds);
    }

    protected function cacheKey(string $phone): string
    {
        return "otp:code:{$phone}";
    }

    /**
     * Keyed with the app key and the number, so a leaked cache entry is useless on its own.
     */
    protected function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', "{$phone}|{$code}", (string) config('app.key'));
    }
}
