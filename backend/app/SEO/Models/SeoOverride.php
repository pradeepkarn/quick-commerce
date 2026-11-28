<?php

namespace App\SEO\Models;

use App\Content\Models\ContentMedia;
use App\SEO\Enums\SeoSubjectType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property SeoSubjectType $subject_type
 * @property string $subject_key
 * @property string|null $title
 * @property string|null $description
 * @property int|null $og_media_id
 * @property bool $noindex
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property ContentMedia|null $ogMedia
 */
class SeoOverride extends Model
{
    protected $fillable = [
        'subject_type',
        'subject_key',
        'title',
        'description',
        'og_media_id',
        'noindex',
        'updated_by',
    ];

    /**
     * The share image (og:image) an admin picked for the page.
     *
     * @return BelongsTo<ContentMedia, $this>
     */
    public function ogMedia(): BelongsTo
    {
        return $this->belongsTo(ContentMedia::class, 'og_media_id');
    }

    protected function casts(): array
    {
        return [
            'subject_type' => SeoSubjectType::class,
            'noindex' => 'boolean',
        ];
    }
}
