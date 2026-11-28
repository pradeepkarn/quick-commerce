<?php

namespace App\Ai\Support;

/**
 * The outcome of a background "write with AI" job (WriteProductCopyJob), with the product copy's shape.
 * Stored through AiJobResult.
 */
final class ProductCopyResult
{
    public const PENDING = AiJobResult::PENDING;

    public const DONE = AiJobResult::DONE;

    public const FAILED = AiJobResult::FAILED;

    public static function start(string $token): void
    {
        AiJobResult::start($token);
    }

    /**
     * @phpstan-impure It changes when the page gives up or an answer arrives
     */
    public static function isWaiting(string $token): bool
    {
        return AiJobResult::isWaiting($token);
    }

    /**
     * @param  array{title: string, description: string, highlights: list<string>, generic_name: string, specs: array<string, string>}  $copy
     */
    public static function succeed(string $token, array $copy): void
    {
        AiJobResult::succeed($token, $copy);
    }

    public static function fail(string $token, string $message): void
    {
        AiJobResult::fail($token, $message);
    }

    /**
     * @return array{status: string, copy?: array{title: string, description: string, highlights: list<string>, generic_name: string, specs: array<string, string>}, error?: string}|null
     */
    public static function get(string $token): ?array
    {
        $result = AiJobResult::get($token);

        return match ($result['status'] ?? null) {
            self::PENDING => ['status' => self::PENDING],
            self::FAILED => ['status' => self::FAILED, 'error' => $result['error'] ?? ''],
            self::DONE => ['status' => self::DONE, 'copy' => self::copy($result['payload'] ?? [])],
            default => null,
        };
    }

    public static function forget(string $token): void
    {
        AiJobResult::forget($token);
    }

    /**
     * The stored answer, read back with the shape the wizard expects.
     *
     * @param  array<mixed>  $copy
     * @return array{title: string, description: string, highlights: list<string>, generic_name: string, specs: array<string, string>}
     */
    private static function copy(array $copy): array
    {
        $highlights = is_array($copy['highlights'] ?? null) ? $copy['highlights'] : [];
        $specs = is_array($copy['specs'] ?? null) ? $copy['specs'] : [];

        return [
            'title' => is_string($copy['title'] ?? null) ? $copy['title'] : '',
            'description' => is_string($copy['description'] ?? null) ? $copy['description'] : '',
            'highlights' => array_values(array_filter($highlights, 'is_string')),
            'generic_name' => is_string($copy['generic_name'] ?? null) ? $copy['generic_name'] : '',
            'specs' => array_filter($specs, fn ($value, $code) => is_string($code) && is_string($value), ARRAY_FILTER_USE_BOTH),
        ];
    }
}
