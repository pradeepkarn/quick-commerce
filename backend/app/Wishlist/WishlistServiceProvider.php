<?php

namespace App\Wishlist;

use App\Wishlist\Listeners\MergeGuestWishlistOnLogin;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Wishlist (docs/prompts/wishlist-share.md).
 */
class WishlistServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(WishlistService::class);
    }

    public function boot(): void
    {
        Event::listen(Login::class, MergeGuestWishlistOnLogin::class);
    }
}
