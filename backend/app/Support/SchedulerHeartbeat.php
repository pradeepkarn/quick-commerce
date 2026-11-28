<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Records each scheduler run so admin can see whether the server's cron job (`schedule:run` every minute) is working.
 */
class SchedulerHeartbeat
{
    public const CACHE_KEY = 'scheduler.last_ran_at';

    /**
     * The scheduler runs every minute; quieter than this means the cron job has stopped.
     */
    public const STALE_AFTER_MINUTES = 10;

    public static function beat(): void
    {
        Cache::forever(self::CACHE_KEY, now()->toIso8601String());
    }

    public static function lastRanAt(): ?Carbon
    {
        $value = Cache::get(self::CACHE_KEY);

        return is_string($value) ? Carbon::parse($value) : null;
    }

    public static function isHealthy(): bool
    {
        $last = self::lastRanAt();

        return $last !== null && $last->greaterThan(now()->subMinutes(self::STALE_AFTER_MINUTES));
    }
}
