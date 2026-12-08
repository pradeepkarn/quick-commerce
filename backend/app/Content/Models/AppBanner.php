<?php

namespace App\Content\Models;

use App\Content\Enums\AppBannerLinkType;
use App\Models\Admin;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A banner in the customer app's home carousel.
 *
 * @property int $id
 * @property int $content_media_id
 * @property string $alt_text
 * @property AppBannerLinkType $link_type
 * @property string $link_value
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property int $sort_order
 * @property bool $is_active
 * @property int|null $updated_by_admin_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ContentMedia $media
 */
class AppBanner extends Model
{
    protected $table = 'app_banners';

    protected $fillable = [
        'content_media_id',
        'alt_text',
        'link_type',
        'link_value',
        'starts_at',
        'ends_at',
        'sort_order',
        'is_active',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'link_type' => AppBannerLinkType::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<ContentMedia, $this>
     */
    public function media(): BelongsTo
    {
        return $this->belongsTo(ContentMedia::class, 'content_media_id');
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function updatedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }

    /**
     * Active and inside its dates (either date may be empty).
     *
     * @param  Builder<AppBanner>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $now = now();
        $query->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    public function isLive(): bool
    {
        $now = now();

        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->lessThanOrEqualTo($now))
            && ($this->ends_at === null || $this->ends_at->greaterThan($now));
    }
}
