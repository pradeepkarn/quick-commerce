<?php

namespace App\SEO;

use Illuminate\Support\Str;

readonly class SeoData
{
    public function __construct(
        public ?string $title = null,
        public ?string $description = null,
        public ?string $canonical = null,
        public string $robots = 'index, follow, max-image-preview:large',
        public string $ogType = 'website',
        public ?string $ogImage = null,
        public ?string $ogImageAlt = null,
        /** @var list<array<string, mixed>> JSON-LD graphs, each output as its own script block */
        public array $schema = [],
    ) {}

    /**
     * Factory method with sensible fallbacks and sanitization.
     *
     * @param  list<array<string, mixed>>  $schema  JSON-LD graphs
     */
    public static function make(
        ?string $title = null,
        ?string $description = null,
        ?string $canonical = null,
        ?string $robots = null,
        ?string $ogType = null,
        ?string $ogImage = null,
        ?string $ogImageAlt = null,
        array $schema = [],
    ): self {
        return new self(
            title: $title ? trim($title) : null,
            description: self::sanitizeDescription($description),
            canonical: self::sanitizeCanonicalUrl($canonical),
            robots: $robots ? trim($robots) : 'index, follow, max-image-preview:large',
            ogType: $ogType ?: 'website',
            ogImage: $ogImage ? trim($ogImage) : null,
            ogImageAlt: $ogImageAlt ? trim($ogImageAlt) : null,
            schema: array_values(array_filter($schema)),
        );
    }

    /**
     * Whether search engines may index the site: config seo.indexing (SEO_INDEXING) when set, otherwise only in
     * production.
     */
    public static function indexingAllowed(): bool
    {
        $setting = config('seo.indexing');

        if ($setting === null || $setting === '') {
            return app()->environment('production');
        }

        return filter_var($setting, FILTER_VALIDATE_BOOL);
    }

    /**
     * Search results cut titles off at roughly this many characters.
     */
    public const TITLE_LIMIT = 60;

    /**
     * Build the <title>: "{title} - {brand}", without a duplicate brand suffix, and shortened at a word
     * boundary so the whole tag stays within TITLE_LIMIT. og:title keeps the full title.
     */
    public function formattedTitle(?string $brand = null): string
    {
        $brandName = $brand ?: (function_exists('brand_name') ? brand_name() : config('app.name', 'Marketplace'));

        if (blank($this->title)) {
            return $brandName;
        }

        // If the title already contains or ends with the brand name, don't duplicate it
        if (Str::endsWith($this->title, $brandName) || Str::contains($this->title, " - {$brandName}")) {
            return self::shorten($this->title, self::TITLE_LIMIT);
        }

        $suffix = " - {$brandName}";

        return self::shorten($this->title, max(20, self::TITLE_LIMIT - mb_strlen($suffix))).$suffix;
    }

    /**
     * Cut text at the last word boundary within $limit characters, ending with an ellipsis.
     */
    protected static function shorten(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $cut = mb_substr($text, 0, $limit - 1);
        $lastSpace = mb_strrpos($cut, ' ');

        if ($lastSpace !== false && $lastSpace > $limit / 2) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }

        return rtrim($cut, ' ,;.:-|').'…';
    }

    /**
     * Text an admin typed for a title or description, as it is stored and shown: no HTML, one line, null when
     * nothing is left.
     */
    public static function plainText(?string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));

        return $text === '' ? null : $text;
    }

    /**
     * Sanitize description: strip HTML tags/markdown, normalize spaces,
     * and truncate cleanly at a word boundary around 155 characters.
     */
    public static function sanitizeDescription(?string $text, int $limit = 155): ?string
    {
        if (blank($text)) {
            return null;
        }

        // Strip HTML tags and entities
        $clean = strip_tags(html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        // Collapse multiple whitespaces/newlines to a single space
        $clean = preg_replace('/\s+/', ' ', trim($clean));

        if (mb_strlen($clean) <= $limit) {
            return $clean;
        }

        // Truncate at word boundary
        $truncated = mb_substr($clean, 0, $limit);
        $lastSpace = mb_strrpos($truncated, ' ');

        if ($lastSpace !== false && $lastSpace > ($limit - 30)) {
            $truncated = mb_substr($truncated, 0, $lastSpace);
        }

        return rtrim($truncated, ',;.:-').'...';
    }

    /**
     * Sanitize canonical URL: strip tracking parameters (utm_*, fbclid, gclid).
     */
    public static function sanitizeCanonicalUrl(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return $url;
        }

        $scheme = $parts['scheme'] ?? 'http';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = $parts['path'] ?? '/';

        $cleanUrl = "{$scheme}://{$host}{$port}{$path}";

        if (! empty($parts['query'])) {
            parse_str($parts['query'], $queryParams);

            // Strip tracking parameters
            $filteredParams = [];
            foreach ($queryParams as $key => $val) {
                // parse_str() gives numeric names ("0=x") integer keys
                $name = (string) $key;
                if (
                    str_starts_with($name, 'utm_') ||
                    in_array($name, ['fbclid', 'gclid', 'ref', 'source'], true)
                ) {
                    continue;
                }
                $filteredParams[$key] = $val;
            }

            if (! empty($filteredParams)) {
                $cleanUrl .= '?'.http_build_query($filteredParams);
            }
        }

        return $cleanUrl;
    }
}
