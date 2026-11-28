<?php

namespace App\SEO\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Site-wide SEO settings: a single row, read through SeoSettingsService.
 *
 * @property int $id
 * @property string|null $default_description
 * @property int|null $default_og_media_id
 * @property array<string, string>|null $title_patterns
 * @property array<string, string>|null $description_patterns
 * @property string|null $google_verification
 * @property string|null $bing_verification
 * @property int|null $updated_by
 */
class SeoSetting extends Model
{
    protected $fillable = [
        'default_description',
        'default_og_media_id',
        'title_patterns',
        'description_patterns',
        'google_verification',
        'bing_verification',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'title_patterns' => 'array',
            'description_patterns' => 'array',
        ];
    }
}
