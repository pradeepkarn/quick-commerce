<?php

namespace App\Accounts\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * "Sell on WaahShop" in the customer app: a one-time link that opens the seller application on the website, signed
 * in as the same account, so the person never has a second account. The link works once and only for a few minutes;
 * only a hash of it is stored.
 */
class SellerApplyHandoff
{
    public const TTL_MINUTES = 5;

    /**
     * A new link for this account.
     */
    public function linkFor(User $user): string
    {
        $token = Str::random(64);
        Cache::put($this->key($token), (int) $user->getKey(), now()->addMinutes(self::TTL_MINUTES));

        return route('seller.apply.handoff', ['token' => $token]);
    }

    /**
     * The account a link belongs to, using the link up; null when it is unknown, used or expired, or the account
     * cannot sign in on the website this way (inactive, or protected by two-factor sign-in).
     */
    public function redeem(string $token): ?User
    {
        $userId = Cache::pull($this->key($token));
        if (! is_int($userId)) {
            return null;
        }

        $user = User::query()->whereKey($userId)->first();

        return $user && $user->is_active && ! $user->two_factor_confirmed_at ? $user : null;
    }

    protected function key(string $token): string
    {
        return 'seller-apply-handoff:'.hash('sha256', $token);
    }
}
