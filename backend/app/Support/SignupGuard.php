<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Keeps sign-up bots out of the customer register form (2026-11-10: accounts like "OQUELGLcuayzjweelUeM" with
 * dot-stuffed Gmail addresses, posted from anonymising networks). Every check is invisible to real customers.
 *
 * - a hidden field people never see or fill (bots fill every field);
 * - the form must be open a few seconds before it is sent, and not reused for hours (the start time is encrypted);
 * - a few sign-ups per network address per hour and per day;
 * - names that look like random letters, and Gmail addresses padded with dots, are refused;
 * - a Gmail address that is the same inbox as an existing account (Gmail ignores dots and "+tags") is refused.
 */
final class SignupGuard
{
    /** The hidden trap field; its name looks tempting to bots */
    public const HONEYPOT = 'website';

    /** The encrypted moment the form was shown */
    public const STARTED = 'form_started';

    public const MIN_SECONDS = 3;

    public const MAX_SECONDS = 7200;

    public const PER_HOUR = 3;

    public const PER_DAY = 10;

    /**
     * The value for the hidden "form started" field.
     */
    public static function startToken(): string
    {
        return Crypt::encryptString((string) now()->getTimestamp());
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public static function check(array $input, ?string $ip): void
    {
        $ip = (string) $ip;

        // 1. Hidden field filled, or the form was sent too fast, too late or without its start time: a bot
        if (filled($input[self::HONEYPOT] ?? null) || ! self::filledAtHumanSpeed($input[self::STARTED] ?? null)) {
            self::refuse($ip, 'bot check', $input);
        }

        // 2. Too many sign-ups from one address
        foreach (['hour' => [self::PER_HOUR, 3600], 'day' => [self::PER_DAY, 86400]] as $window => [$max, $seconds]) {
            $key = "signup:{$window}:{$ip}";
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw ValidationException::withMessages(['email' => 'Too many accounts were created from your connection. Please try again later.']);
            }
        }

        $name = trim((string) ($input['name'] ?? ''));
        if (self::looksRandom($name)) {
            throw ValidationException::withMessages(['name' => 'Please enter your real name.']);
        }

        $email = strtolower(trim((string) ($input['email'] ?? '')));
        if (self::isGmail($email) && substr_count(self::localPart($email), '.') >= 3) {
            throw ValidationException::withMessages(['email' => 'Please use your usual email address, without extra dots.']);
        }
        if (self::isGmail($email) && self::sameGmailInboxExists($email)) {
            throw ValidationException::withMessages(['email' => 'An account with this email address already exists. Try signing in instead.']);
        }
    }

    /**
     * Count a sign-up that went through, for the per-address limits.
     */
    public static function recordSignup(?string $ip): void
    {
        RateLimiter::hit('signup:hour:'.$ip, 3600);
        RateLimiter::hit('signup:day:'.$ip, 86400);
    }

    public static function filledAtHumanSpeed(mixed $token): bool
    {
        if (! is_string($token) || $token === '') {
            return false;
        }

        try {
            $started = (int) Crypt::decryptString($token);
        } catch (DecryptException) {
            return false;
        }

        $elapsed = now()->getTimestamp() - $started;

        return $elapsed >= self::MIN_SECONDS && $elapsed <= self::MAX_SECONDS;
    }

    /**
     * "OQUELGLcuayzjweelUeM": one long word with capitals scattered inside it, or letters with no vowels.
     */
    public static function looksRandom(string $name): bool
    {
        foreach (preg_split('/\s+/u', $name) ?: [] as $word) {
            $letters = (string) preg_replace('/[^\p{L}]/u', '', $word);
            $length = mb_strlen($letters);
            if ($length < 8 || ! preg_match('/^[A-Za-z]+$/', $letters)) {
                continue; // short words and names in Indian scripts are left alone
            }

            $innerCapitals = preg_match_all('/[A-Z]/', substr($letters, 1));
            $hasLower = preg_match('/[a-z]/', $letters) === 1;
            if ($hasLower && $innerCapitals >= 3) {
                return true;
            }

            if (! preg_match('/[aeiouy]/i', $letters)) {
                return true;
            }
        }

        return false;
    }

    public static function isGmail(string $email): bool
    {
        return in_array(substr(strrchr($email, '@') ?: '', 1), ['gmail.com', 'googlemail.com'], true);
    }

    /**
     * The inbox Gmail delivers to: no dots, no "+tag", one domain.
     */
    public static function canonicalGmail(string $email): string
    {
        $local = explode('+', self::localPart(strtolower($email)))[0];

        return str_replace('.', '', $local).'@gmail.com';
    }

    private static function sameGmailInboxExists(string $email): bool
    {
        $canonical = self::canonicalGmail($email);
        $local = explode('@', $canonical)[0];

        // Only Gmail accounts that start with the same letter can be the same inbox
        return User::query()
            ->where(fn ($q) => $q->where('email', 'like', '%@gmail.com')->orWhere('email', 'like', '%@googlemail.com'))
            ->where('email', 'like', $local[0].'%')
            ->pluck('email')
            ->contains(fn (string $existing) => self::canonicalGmail($existing) === $canonical);
    }

    private static function localPart(string $email): string
    {
        return (string) strstr($email, '@', true);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    private static function refuse(string $ip, string $reason, array $input): never
    {
        Log::info('Sign-up refused', ['reason' => $reason, 'ip' => $ip, 'email' => (string) ($input['email'] ?? '')]);

        throw ValidationException::withMessages(['email' => 'Something went wrong with the form. Please reload the page and try again.']);
    }
}
