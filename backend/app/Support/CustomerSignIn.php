<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * The last step of signing a customer in without a password (mobile OTP, Google): refuses deactivated accounts,
 * hands customers with two-factor authentication to Fortify's challenge, otherwise logs in.
 */
class CustomerSignIn
{
    /**
     * Sign the customer in and return where to send them next.
     *
     * @throws InvalidArgumentException when the account is deactivated
     */
    public static function complete(User $user, bool $remember = true): string
    {
        if (! $user->is_active) {
            throw new InvalidArgumentException(__('This account is deactivated. Please contact support.'));
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            // Fortify's challenge finishes the sign-in from these keys
            session()->put(['login.id' => $user->getKey(), 'login.remember' => $remember]);

            return route('two-factor.login');
        }

        Auth::login($user, $remember);
        session()->regenerate();

        return (string) session()->pull('url.intended', url(config('fortify.home')));
    }
}
