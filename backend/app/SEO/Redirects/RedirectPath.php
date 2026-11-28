<?php

namespace App\SEO\Redirects;

/**
 * One way of writing an address, so "/Shop/Products/?category=Soft-Toys&utm_source=x" and
 * "shop/products?category=soft-toys" are the same redirect source.
 */
final class RedirectPath
{
    /** Query parameters that never decide where a page is */
    public const IGNORED_PARAMS = ['page', 'gclid', 'fbclid', 'ref', 'srsltid'];

    /**
     * Path and query as stored: lowercase, no host, no leading or trailing slash, query sorted.
     */
    public static function normalise(string $address): string
    {
        $parts = parse_url(trim($address)) ?: [];
        $path = strtolower(trim(rawurldecode((string) ($parts['path'] ?? '')), '/'));

        $query = self::query((string) ($parts['query'] ?? ''), keepIgnored: true);

        return $query === '' ? $path : $path.'?'.$query;
    }

    /**
     * Ways to look an address up, most specific first: as asked, without paging and tracking, then the path alone.
     *
     * @return list<string>
     */
    public static function candidates(string $address): array
    {
        $parts = parse_url(trim($address)) ?: [];
        $path = strtolower(trim(rawurldecode((string) ($parts['path'] ?? '')), '/'));
        $raw = (string) ($parts['query'] ?? '');

        $full = self::query($raw, keepIgnored: true);
        $meaningful = self::query($raw, keepIgnored: false);

        return array_values(array_unique(array_filter([
            $full !== '' ? $path.'?'.$full : null,
            $meaningful !== '' ? $path.'?'.$meaningful : null,
            $path,
        ], fn ($candidate) => $candidate !== null)));
    }

    /**
     * The query parameters, lowercased and sorted; paging and tracking ones dropped unless kept.
     */
    public static function query(string $raw, bool $keepIgnored): string
    {
        parse_str($raw, $params);

        $kept = [];
        foreach ($params as $name => $value) {
            $name = strtolower((string) $name);
            if (! is_scalar($value) || $value === '') {
                continue;
            }
            if (! $keepIgnored && (in_array($name, self::IGNORED_PARAMS, true) || str_starts_with($name, 'utm_'))) {
                continue;
            }
            $kept[$name] = strtolower(trim((string) $value));
        }
        ksort($kept);

        return http_build_query($kept);
    }

    /**
     * A query parameter's value, lowercased, or null.
     */
    public static function param(string $address, string $name): ?string
    {
        parse_str((string) (parse_url($address, PHP_URL_QUERY) ?: ''), $params);
        $value = $params[$name] ?? null;

        return is_scalar($value) && trim((string) $value) !== '' ? strtolower(trim((string) $value)) : null;
    }
}
