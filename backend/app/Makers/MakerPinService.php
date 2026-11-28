<?php

namespace App\Makers;

use App\Makers\Models\Maker;
use DomainException;
use Illuminate\Support\Facades\Hash;

/**
 * Makers sign in to their own page with mobile and a 6-digit PIN (docs/prompts/artisan-makers.md, A4a). Admin sets a
 * PIN and sends it on WhatsApp; the maker chooses their own on first sign-in. Five wrong tries lock that mobile for
 * 15 minutes. Only the hash is stored.
 */
class MakerPinService
{
    public const LENGTH = 6;

    public const MAX_TRIES = 5;

    public const LOCK_MINUTES = 15;

    /**
     * A new PIN set by admin, to send to the maker. Shown once; signs out any phone already signed in.
     */
    public function issue(Maker $maker, int $adminId): string
    {
        if ($maker->status !== Maker::ACTIVE) {
            throw new DomainException('Mark the maker active before giving them a PIN.');
        }

        do {
            $pin = str_pad((string) random_int(0, 999999), self::LENGTH, '0', STR_PAD_LEFT);
        } while ($this->isWeak($pin, $maker->mobile));

        $maker->forceFill([
            'pin_hash' => Hash::make($pin),
            'pin_must_change' => true,
            'pin_set_at' => now(),
            'pin_set_by_admin_id' => $adminId,
            'pin_failed_attempts' => 0,
            'pin_locked_until' => null,
            'remember_token' => null,
        ])->save();

        return $pin;
    }

    /**
     * Checks a sign-in. The same "wrong" answer for an unknown mobile, a maker who can't sign in and a wrong PIN, so
     * nobody can find out which mobiles are makers.
     *
     * @return array{maker: Maker|null, error: string|null, minutes: int} error: wrong | locked
     */
    public function attempt(string $mobileTyped, string $pin): array
    {
        $mobile = Maker::normaliseMobile($mobileTyped);
        $maker = $mobile !== null ? Maker::where('mobile', $mobile)->first() : null;

        if ($maker === null || ! $maker->canSignIn()) {
            Hash::check($pin, '$2y$12$'.str_repeat('a', 53)); // same time taken as a real check

            return ['maker' => null, 'error' => 'wrong', 'minutes' => 0];
        }

        if ($maker->pin_locked_until !== null && $maker->pin_locked_until->isFuture()) {
            return ['maker' => null, 'error' => 'locked', 'minutes' => $this->minutesLeft($maker)];
        }

        if (! Hash::check($pin, (string) $maker->pin_hash)) {
            $tries = $maker->pin_failed_attempts + 1;
            if ($tries >= self::MAX_TRIES) {
                $maker->forceFill(['pin_failed_attempts' => 0, 'pin_locked_until' => now()->addMinutes(self::LOCK_MINUTES)])->save();

                return ['maker' => null, 'error' => 'locked', 'minutes' => self::LOCK_MINUTES];
            }
            $maker->forceFill(['pin_failed_attempts' => $tries])->save();

            return ['maker' => null, 'error' => 'wrong', 'minutes' => 0];
        }

        $maker->forceFill(['pin_failed_attempts' => 0, 'pin_locked_until' => null, 'last_signed_in_at' => now()])->save();

        return ['maker' => $maker, 'error' => null, 'minutes' => 0];
    }

    /**
     * The maker chooses their own PIN. Returns an error key (MakerText) or null when saved.
     */
    public function change(Maker $maker, string $pin, string $confirm): ?string
    {
        if (! preg_match('/^\d{'.self::LENGTH.'}$/', $pin)) {
            return 'pin_digits';
        }
        if ($pin !== $confirm) {
            return 'pin_mismatch';
        }
        if ($this->isWeak($pin, $maker->mobile)) {
            return 'pin_weak';
        }

        $maker->forceFill([
            'pin_hash' => Hash::make($pin),
            'pin_must_change' => false,
            'pin_set_at' => now(),
            'pin_set_by_admin_id' => null,
        ])->save();

        return null;
    }

    /** Easy to guess: one digit repeated, a run up or down (123456, 987654), or the end of their own mobile. */
    public function isWeak(string $pin, ?string $mobile = null): bool
    {
        if (count(array_unique(str_split($pin))) === 1) {
            return true;
        }
        if (str_contains('0123456789', $pin) || str_contains('9876543210', $pin)) {
            return true;
        }

        return filled($mobile) && str_ends_with((string) $mobile, $pin);
    }

    public function minutesLeft(Maker $maker): int
    {
        return $maker->pin_locked_until === null ? 0 : max(1, (int) ceil(now()->diffInSeconds($maker->pin_locked_until, false) / 60));
    }
}
