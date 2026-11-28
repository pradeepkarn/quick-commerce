<?php

namespace App\SEO\Schema;

class JsonLd
{
    /**
     * Encode a schema.org graph for a <script type="application/ld+json"> block. JSON_HEX_TAG turns "<" and ">"
     * into < / >, so seller or review text containing "</script>" cannot close the tag early.
     *
     * @param  array<string, mixed>  $data
     */
    public static function encode(array $data): string
    {
        return json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Plain text for a schema field: tags stripped, entities decoded, whitespace collapsed, cut at $limit.
     */
    public static function text(?string $value, int $limit = 5000): ?string
    {
        if (blank($value)) {
            return null;
        }

        $clean = strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));

        if ($clean === '') {
            return null;
        }

        return mb_strlen($clean) > $limit ? rtrim(mb_substr($clean, 0, $limit - 1)).'…' : $clean;
    }
}
