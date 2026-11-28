<?php

namespace App\Ai\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\PendingDispatch;

/**
 * The timing rules shared by background AI jobs (product writing, blog drafts), and how to start one.
 */
final class AiBackground
{
    /**
     * Seconds the provider may take in the background.
     */
    public static function providerTimeout(): int
    {
        return (int) config('ai.background_timeout', 150);
    }

    /**
     * Seconds the page waits in all, from the click.
     */
    public static function pageWaitSeconds(): int
    {
        return self::providerTimeout() + 60;
    }

    /**
     * Whether a job that waited this long in the queue could still answer before the page gives up.
     */
    public static function startedTooLate(int $queuedAt): bool
    {
        return now()->getTimestamp() - $queuedAt + self::providerTimeout() > self::pageWaitSeconds();
    }

    /**
     * Whether a queue is set up for AI jobs; without one they run at once inside the request (a PC, tests).
     */
    public static function queued(): bool
    {
        return filled(config('ai.queue_connection'));
    }

    /**
     * Queue the job on the AI queue.
     */
    public static function dispatch(ShouldQueue $job): PendingDispatch
    {
        return (new PendingDispatch($job))
            ->onConnection((string) config('ai.queue_connection'))
            ->onQueue((string) config('ai.queue', 'ai'));
    }
}
