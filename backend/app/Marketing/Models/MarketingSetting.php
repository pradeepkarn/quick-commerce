<?php

namespace App\Marketing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Single-row marketing email settings (docs/prompts/brevo.md).
 *
 * @property int $id
 * @property bool $enabled Sync with Brevo on or off
 * @property int|null $customers_list_id Brevo list for customers who opted in
 * @property int|null $newsletter_list_id Brevo list for footer sign-ups without an account
 */
class MarketingSetting extends Model
{
    public const CACHE_KEY = 'marketing.settings';

    protected $fillable = ['enabled', 'customers_list_id', 'newsletter_list_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'customers_list_id' => 'integer',
            'newsletter_list_id' => 'integer',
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
            $setting->forceFill(['enabled' => false]);
        }

        return $setting;
    }

    /** Switched on, with an API key and both lists chosen. */
    public function isActive(): bool
    {
        return $this->enabled
            && filled(config('services.brevo.api_key'))
            && $this->customers_list_id
            && $this->newsletter_list_id;
    }
}
