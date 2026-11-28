<?php

namespace App\SEO\Services;

use App\SEO\Enums\SeoSubjectType;
use App\SEO\SeoData;
use Illuminate\Support\Str;

/**
 * Applies an admin's SEO for a page on top of the SeoData the page built itself. Canonical, og:type and JSON-LD
 * always stay the page's own.
 */
class SeoResolver
{
    public const NOINDEX_ROBOTS = 'noindex, follow';

    public function __construct(
        protected SeoOverrideService $overrides
    ) {}

    public function apply(SeoSubjectType $type, string|int $key, SeoData $default): SeoData
    {
        $override = $this->overrides->find($type, $key);
        if (! $override) {
            return $default;
        }

        // A page the code already keeps out of search engines stays out, whatever the override says
        $robots = $override->noindex && ! Str::contains($default->robots, 'noindex')
            ? self::NOINDEX_ROBOTS
            : $default->robots;

        $image = $override->og_media_id ? $override->ogMedia : null;

        // The page's own values were sanitised when it built them; only the admin's text goes through that again
        return new SeoData(
            title: $override->title ? trim($override->title) : $default->title,
            description: $override->description ? SeoData::sanitizeDescription($override->description) : $default->description,
            canonical: $default->canonical,
            robots: $robots,
            ogType: $default->ogType,
            ogImage: $image ? url($image->url()) : $default->ogImage,
            ogImageAlt: $image ? ($image->alt_text ?: $default->ogImageAlt) : $default->ogImageAlt,
            schema: $default->schema,
        );
    }
}
