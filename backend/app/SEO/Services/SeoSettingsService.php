<?php

namespace App\SEO\Services;

use App\Content\Models\ContentMedia;
use App\SEO\Models\SeoSetting;
use App\SEO\SeoData;
use App\SEO\Support\TitlePattern;
use App\Services\AdminActivityLogger;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Site-wide SEO settings, per install. Cached as a plain array (the cache only takes listed classes).
 *
 * @phpstan-type SeoSettingsArray array{
 *     google_verification: ?string,
 *     bing_verification: ?string,
 *     default_description: ?string,
 *     default_og_media_id: ?int,
 *     default_og_image: ?string,
 *     title_patterns: array<string, string>,
 *     description_patterns: array<string, string>
 * }
 */
class SeoSettingsService
{
    /** Versioned: an install that cached an older shape of the array reads a fresh one */
    public const CACHE_KEY = 'seo.settings.v2';

    /** @var SeoSettingsArray */
    protected const EMPTY = [
        'google_verification' => null,
        'bing_verification' => null,
        'default_description' => null,
        'default_og_media_id' => null,
        'default_og_image' => null,
        'title_patterns' => [],
        'description_patterns' => [],
    ];

    /** What a verification code may contain; anything else could break out of the meta tag */
    public const VERIFICATION_PATTERN = '/^[A-Za-z0-9_-]{1,100}$/';

    public const DESCRIPTION_MAX = 320;

    /** @var SeoSettingsArray|null */
    protected ?array $memo = null;

    /**
     * @return SeoSettingsArray
     */
    public function get(): array
    {
        return $this->memo ??= [...self::EMPTY, ...(array) Cache::rememberForever(self::CACHE_KEY, function () {
            $setting = SeoSetting::query()->first();
            $image = $setting?->default_og_media_id ? ContentMedia::find($setting->default_og_media_id) : null;

            return [
                'google_verification' => $setting?->google_verification,
                'bing_verification' => $setting?->bing_verification,
                'default_description' => $setting?->default_description,
                'default_og_media_id' => $image?->id,
                'default_og_image' => $image ? url($image->url()) : null,
                'title_patterns' => array_filter((array) ($setting->title_patterns ?? []), 'is_string'),
                'description_patterns' => array_filter((array) ($setting->description_patterns ?? []), 'is_string'),
            ];
        })];
    }

    /**
     * The pattern an admin set for a page kind's title or description, if any.
     *
     * @param  'title'|'description'  $field
     */
    public function pattern(string $kind, string $field): ?string
    {
        $patterns = $this->get()[$field === 'title' ? 'title_patterns' : 'description_patterns'];

        return filled($patterns[$kind] ?? null) ? $patterns[$kind] : null;
    }

    /**
     * Save the search engine verification codes. Each may be the code itself or the whole meta tag the search
     * engine shows; empty removes it.
     *
     * @throws InvalidArgumentException when a value is not a valid code
     */
    public function saveVerification(?string $google, ?string $bing, ?int $adminId = null): void
    {
        $this->saveFields([
            'google_verification' => $this->parseVerificationCode($google),
            'bing_verification' => $this->parseVerificationCode($bing),
        ], $adminId);
    }

    /**
     * Save title and description patterns per page kind; empty removes one.
     *
     * @param  array<string, string|null>  $titlePatterns
     * @param  array<string, string|null>  $descriptionPatterns
     *
     * @throws InvalidArgumentException naming the first unknown placeholder
     */
    public function savePatterns(array $titlePatterns, array $descriptionPatterns, ?int $adminId = null): void
    {
        $this->saveFields([
            'title_patterns' => $this->cleanPatterns($titlePatterns),
            'description_patterns' => $this->cleanPatterns($descriptionPatterns),
        ], $adminId);
    }

    /**
     * Save the site description (home page fallback) and the default share image.
     */
    public function saveDefaults(?string $description, ?int $ogMediaId, ?int $adminId = null): void
    {
        $description = SeoData::plainText($description);
        if ($description !== null && mb_strlen($description) > self::DESCRIPTION_MAX) {
            throw new InvalidArgumentException('The site description can be at most '.self::DESCRIPTION_MAX.' characters.');
        }

        if ($ogMediaId !== null && ! ContentMedia::whereKey($ogMediaId)->exists()) {
            throw new InvalidArgumentException('That image is no longer in the media library.');
        }

        $this->saveFields(['default_description' => $description, 'default_og_media_id' => $ogMediaId], $adminId);
    }

    /**
     * The code from a pasted value: either the code, or a meta tag whose content="…" holds it.
     *
     * @throws InvalidArgumentException
     */
    public function parseVerificationCode(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        if (str_contains($value, '<') && preg_match('/content\s*=\s*["\']([^"\']*)["\']/i', $value, $match)) {
            $value = trim($match[1]);
        }

        if (! preg_match(self::VERIFICATION_PATTERN, $value)) {
            throw new InvalidArgumentException('Paste the code (letters, digits, - and _ only) or the whole meta tag.');
        }

        return $value;
    }

    /**
     * @param  array<string, string|null>  $patterns
     * @return array<string, string>
     *
     * @throws InvalidArgumentException
     */
    public function cleanPatterns(array $patterns): array
    {
        $clean = [];

        foreach ($patterns as $kind => $pattern) {
            if (! isset(TitlePattern::PLACEHOLDERS[$kind])) {
                continue;
            }

            $pattern = SeoData::plainText($pattern);
            if ($pattern === null) {
                continue;
            }

            if (mb_strlen($pattern) > TitlePattern::MAX_LENGTH) {
                throw new InvalidArgumentException('A pattern can be at most '.TitlePattern::MAX_LENGTH.' characters.');
            }

            $unknown = TitlePattern::unknownPlaceholders($kind, $pattern);
            if ($unknown !== []) {
                throw new InvalidArgumentException("{{$unknown[0]}} is not available here. Use: ".implode(' ', array_map(fn ($p) => "{{$p}}", TitlePattern::PLACEHOLDERS[$kind])).'.');
            }

            $clean[$kind] = $pattern;
        }

        return $clean;
    }

    public function forget(): void
    {
        $this->memo = null;
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    protected function saveFields(array $fields, ?int $adminId): void
    {
        $setting = SeoSetting::query()->first() ?? new SeoSetting;
        $old = array_intersect_key($setting->only(array_keys($fields)), $fields);

        $setting->fill([...$fields, 'updated_by' => $adminId])->save();
        $this->forget();

        AdminActivityLogger::log('seo.settings_saved', $setting, ['old' => $old, 'new' => $fields]);
    }
}
