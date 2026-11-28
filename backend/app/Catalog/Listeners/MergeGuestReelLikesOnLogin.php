<?php

namespace App\Catalog\Listeners;

use App\Catalog\Services\ReelEngagementService;
use App\Models\User;
use Illuminate\Auth\Events\Login;

/**
 * Signing in moves the guest's reel likes to the account (docs/prompts/product-videos.md, V3b).
 */
class MergeGuestReelLikesOnLogin
{
    public function __construct(private readonly ReelEngagementService $engagement) {}

    public function handle(Login $event): void
    {
        if ($event->guard !== 'web' || ! $event->user instanceof User) {
            return;
        }

        $this->engagement->mergeGuestLikes($event->user);
    }
}
