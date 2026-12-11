<?php

namespace App\Accounts\Services;

use App\Mail\SignInCodeMail;
use App\PhoneAuth\Exceptions\OtpThrottledException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

/**
 * One-time codes for email sign-in in the customer app, the email twin of PhoneOtpService: the code lives in the
 * cache as a keyed hash, expires after a few minutes, dies after a few wrong guesses, and sending is limited per
 * address and per IP address.
 */
class EmailCodeService
{
    public const LENGTH = 6;

    public const TTL_MINUTES = 10;

    public const RESEND_AFTER_SECONDS = 30;

    protected const MAX_ATTEMPTS = 5;

    protected const MAX_SENDS_PER_EMAIL_PER_HOUR = 5;

    protected const MAX_SENDS_PER_IP_PER_HOUR = 15;

    /**
     * Whether email sign-in is offered: on production only once a real mailer is set (not "log" or "array").
     */
    public function enabled(): bool
    {
        return ! app()->isProduction() || ! in_array(config('mail.default'), ['log', 'array'], true);
    }

    /**
     * A trimmed, lower-case address, or null when it is not a valid email.
     */
    public static function normalize(?string $input): ?string
    {
        $email = mb_strtolower(trim((string) $input));

        return $email !== '' && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /**
     * Email a new code, replacing any earlier one for the address.
     *
     * @throws OtpThrottledException
     * @throws RuntimeException when the mail could not be sent
     */
    public function send(string $email, ?string $ip = null): void
    {
        $this->throttle("email-code:resend:{$email}", 1, self::RESEND_AFTER_SECONDS, 'Please wait :seconds seconds before asking for another code.');
        $this->throttle("email-code:hour:{$email}", self::MAX_SENDS_PER_EMAIL_PER_HOUR, 3600, 'Too many codes for this email. Try again in :minutes minutes.');
        if ($ip !== null) {
            $this->throttle("email-code:ip:{$ip}", self::MAX_SENDS_PER_IP_PER_HOUR, 3600, 'Too many codes requested. Try again in :minutes minutes.');
        }

        // Locally, with mail written to the log, the code is always 123456 (like phone sign-in)
        $code = app()->isLocal() && config('mail.default') === 'log'
            ? substr('1234567890', 0, self::LENGTH)
            : str_pad((string) random_int(0, 10 ** self::LENGTH - 1), self::LENGTH, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes(self::TTL_MINUTES);

        Cache::put($this->cacheKey($email), ['hash' => $this->hash($email, $code), 'attempts' => 0, 'expires_at' => $expiresAt->getTimestamp()], $expiresAt);

        try {
            Mail::to($email)->send(new SignInCodeMail($code, self::TTL_MINUTES));
        } catch (Throwable $e) {
            Cache::forget($this->cacheKey($email));
            report($e);

            throw new RuntimeException('We could not send the email right now. Please try again in a minute.', previous: $e);
        }
    }

    /**
     * Check a code. A right code is used up; wrong guesses count against it.
     */
    public function verify(string $email, string $code): bool
    {
        $key = $this->cacheKey($email);
        $entry = Cache::get($key);

        if (! is_array($entry) || $entry['expires_at'] < now()->getTimestamp()) {
            return false;
        }

        if (hash_equals($entry['hash'], $this->hash($email, trim($code)))) {
            Cache::forget($key);

            return true;
        }

        $entry['attempts']++;
        if ($entry['attempts'] >= self::MAX_ATTEMPTS) {
            Cache::forget($key);
        } else {
            Cache::put($key, $entry, now()->setTimestamp($entry['expires_at']));
        }

        return false;
    }

    /**
     * Whether a code is waiting for this address (sent, not yet used, expired or guessed out).
     */
    public function hasPendingCode(string $email): bool
    {
        $entry = Cache::get($this->cacheKey($email));

        return is_array($entry) && $entry['expires_at'] >= now()->getTimestamp();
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

    protected function cacheKey(string $email): string
    {
        return 'email-code:code:'.hash('sha256', $email);
    }

    /**
     * Keyed with the app key and the address, so a leaked cache entry is useless on its own.
     */
    protected function hash(string $email, string $code): string
    {
        return hash_hmac('sha256', "{$email}|{$code}", (string) config('app.key'));
    }
}
