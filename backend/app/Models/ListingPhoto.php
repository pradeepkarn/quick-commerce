<?php

namespace App\Models;

use App\Jobs\ResizeListingPhotoJob;
use App\Services\ProductImageResizer;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $listing_id
 * @property string $path
 * @property list<int>|null $resized_widths
 * @property int $sort_order
 * @property int|null $removed_by_admin_id
 * @property CarbonInterface|null $removed_at
 * @property CarbonInterface $created_at
 * @property CarbonInterface $updated_at
 * @property-read Listing $listing
 * @property-read Admin|null $removedByAdmin
 */
class ListingPhoto extends Model
{
    protected $fillable = [
        'listing_id',
        'path',
        'resized_widths',
        'sort_order',
        'removed_by_admin_id',
        'removed_at',
    ];

    protected function casts(): array
    {
        return [
            'resized_widths' => 'array',
            'sort_order' => 'integer',
            'removed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Same WebP copies as product photos, so customer thumbnails stay small
        static::created(function (ListingPhoto $photo) {
            ResizeListingPhotoJob::dispatch($photo->id)->afterCommit();
        });

        static::deleted(function (ListingPhoto $photo) {
            app(ProductImageResizer::class)->deleteResized($photo);
        });
    }

    /** @return BelongsTo<Listing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    /** @return BelongsTo<Admin, $this> */
    public function removedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'removed_by_admin_id');
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('removed_at');
    }

    public function url(?int $width = null): ?string
    {
        if (! $this->path) {
            return null;
        }

        $widths = $this->resized_widths ?? [];
        if ($width !== null && $widths !== []) {
            sort($widths);
            $chosen = collect($widths)->first(fn (int $w) => $w >= $width) ?? end($widths);

            return asset('storage/'.ProductImageResizer::resizedPath(ltrim($this->path, '/'), $chosen));
        }

        return asset('storage/'.ltrim($this->path, '/'));
    }
}
