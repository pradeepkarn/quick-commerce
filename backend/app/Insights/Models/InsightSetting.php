<?php

namespace App\Insights\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Single-row visitor insights settings (docs/prompts/visitor-insights.md). Read on every storefront page, so cached.
 *
 * @property int $id
 * @property bool $tracking_enabled
 * @property bool $recommendations_enabled
 * @property int $retention_days
 * @property string|null $excluded_ips One address per line
 * @property string|null $banner_text
 * @property int $banner_version
 * @property string|null $meta_pixel_id Meta Pixel for Instagram and Facebook ads; empty = off (App\Insights\MetaPixel)
 */
class InsightSetting extends Model
{
    public const CACHE_KEY = 'insights.settings';

    public const DEFAULT_BANNER = 'We use cookies to keep you signed in and remember your cart. With your permission we also '
        .'remember what you look at on Khilauna, only on our own site, to show you products you may like. Nothing is '
        .'shared with advertisers. You can change your choice at any time from "Cookie choices" at the bottom of every page.';

    /** Used instead while the Meta Pixel is on (App\Insights\MetaPixel) */
    public const DEFAULT_BANNER_ADS = 'We use cookies to keep you signed in and remember your cart. With your permission we also '
        .'remember what you look at on Khilauna to show you products you may like, and let Meta (Instagram and Facebook) '
        .'measure visits from our ads. You can change your choice at any time from "Cookie choices" at the bottom of every page.';

    protected $table = 'insight_settings';

    protected $fillable = ['tracking_enabled', 'recommendations_enabled', 'retention_days', 'excluded_ips', 'banner_text', 'banner_version', 'meta_pixel_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tracking_enabled' => 'boolean',
            'recommendations_enabled' => 'boolean',
            'retention_days' => 'integer',
            'banner_version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
    }

    public static function current(): self
    {
        /** @var array<string, mixed>|null $attributes */
        $attributes = Cache::remember(self::CACHE_KEY, 300, fn () => self::query()->first()?->getAttributes());

        $setting = new self;
        if ($attributes !== null) {
            $setting->setRawAttributes($attributes, true);
            $setting->exists = true;
        } else {
            $setting->forceFill(['tracking_enabled' => false, 'recommendations_enabled' => true, 'retention_days' => 180, 'banner_version' => 1]);
        }

        return $setting;
    }

    public function bannerText(): string
    {
        if (filled($this->banner_text)) {
            return (string) $this->banner_text;
        }

        return $this->pixelId() !== null ? self::DEFAULT_BANNER_ADS : self::DEFAULT_BANNER;
    }

    /**
     * The Meta Pixel ID when one is set (digits only), otherwise null: the Pixel is off.
     */
    public function pixelId(): ?string
    {
        $id = trim((string) $this->meta_pixel_id);

        return preg_match('/^\d{6,20}$/', $id) ? $id : null;
    }

    /**
     * @return list<string>
     */
    public function excludedIps(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $this->excluded_ips) ?: [])));
    }
}
