<?php

namespace App\Wishlist\Listeners;

use App\Models\User;
use App\Wishlist\WishlistService;
use Illuminate\Auth\Events\Login;

/**
 * Signing in (password, mobile OTP or Google) moves the guest wishlist into the account (docs/prompts/wishlist-share.md).
 */
class MergeGuestWishlistOnLogin
{
    public function __construct(private readonly WishlistService $wishlist) {}

    public function handle(Login $event): void
    {
        if ($event->guard !== 'web' || ! $event->user instanceof User) {
            return;
        }

        $this->wishlist->mergeGuestIntoUser($event->user);
    }
}
