<?php

namespace App\SEO\Support;

/**
 * Admin-written title/description patterns such as "{title} by {brand}". Each page kind has a fixed list of
 * placeholders, filled from data the page already has. No price or stock: Google keeps snippets for weeks.
 */
class TitlePattern
{
    /** Page kinds (SeoSubjectType values) that take patterns, with their placeholders */
    public const PLACEHOLDERS = [
        'product' => ['title', 'brand', 'category', 'site'],
        'category' => ['name', 'parent', 'site'],
        'vertical' => ['name', 'parent', 'site'],
        'seller' => ['store', 'site'],
    ];

    public const MAX_LENGTH = 200;

    /**
     * Placeholders in a pattern that its page kind does not offer.
     *
     * @return list<string>
     */
    public static function unknownPlaceholders(string $kind, string $pattern): array
    {
        preg_match_all('/\{([^{}]*)\}/', $pattern, $matches);
        $allowed = self::PLACEHOLDERS[$kind] ?? [];

        return array_values(array_unique(array_diff($matches[1], $allowed)));
    }

    /**
     * Fill a pattern. Empty values leave no doubled spaces or dangling separators ("Lamp by" stays, "Lamp - "
     * loses its dash). Null when nothing is left.
     *
     * @param  array<string, string|null>  $values
     */
    public static function fill(string $pattern, array $values): ?string
    {
        $text = preg_replace_callback('/\{([a-z]+)\}/', fn ($m) => (string) ($values[$m[1]] ?? ''), $pattern);
        $text = (string) preg_replace('/\s+/u', ' ', (string) $text);
        $text = trim($text, " \t-|,:·–—");

        return $text === '' ? null : $text;
    }
}
