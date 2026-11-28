<?php

namespace App\Ai\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Where a background AI job leaves its outcome for the page that started it (product writing, blog drafts).
 * Kept in the shared cache under a random token only that page knows. A token the page has given up on is removed,
 * so a late outcome is dropped instead of appearing later (the answer itself is still saved in ai_requests).
 */
final class AiJobResult
{
    public const PENDING = 'pending';

    public const DONE = 'done';

    public const FAILED = 'failed';

    private const TTL_SECONDS = 3600;

    public static function start(string $token): void
    {
        Cache::put(self::key($token), ['status' => self::PENDING], self::TTL_SECONDS);
    }

    /**
     * Whether the page is still waiting for this outcome.
     *
     * @phpstan-impure It changes when the page gives up or an outcome arrives
     */
    public static function isWaiting(string $token): bool
    {
        return (self::get($token)['status'] ?? null) === self::PENDING;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function succeed(string $token, array $payload): void
    {
        if (self::isWaiting($token)) {
            Cache::put(self::key($token), ['status' => self::DONE, 'payload' => $payload], self::TTL_SECONDS);
        }
    }

    public static function fail(string $token, string $message): void
    {
        if (self::isWaiting($token)) {
            Cache::put(self::key($token), ['status' => self::FAILED, 'error' => $message], self::TTL_SECONDS);
        }
    }

    /**
     * @return array{status: string, payload?: array<mixed>, error?: string}|null
     */
    public static function get(string $token): ?array
    {
        $value = Cache::get(self::key($token));
        $status = is_array($value) ? ($value['status'] ?? null) : null;

        return match ($status) {
            self::PENDING => ['status' => self::PENDING],
            self::FAILED => ['status' => self::FAILED, 'error' => (string) ($value['error'] ?? '')],
            self::DONE => is_array($value['payload'] ?? null) ? ['status' => self::DONE, 'payload' => $value['payload']] : null,
            default => null,
        };
    }

    public static function forget(string $token): void
    {
        Cache::forget(self::key($token));
    }

    private static function key(string $token): string
    {
        return 'ai-job:'.$token;
    }
}
