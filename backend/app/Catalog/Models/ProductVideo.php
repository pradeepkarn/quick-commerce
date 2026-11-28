<?php

namespace App\Catalog\Models;

use App\Catalog\Enums\ProductVideoReview;
use App\Catalog\Enums\ProductVideoStatus;
use App\Models\Admin;
use App\Models\Product;
use App\Models\SellerProfile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * A product video (docs/prompts/product-videos.md). Uploaded as-is, then converted in the background into a small
 * MP4 with a poster picture; only `path` and `poster_path` are ever shown.
 *
 * @property int $id
 * @property int $product_id
 * @property int|null $seller_profile_id
 * @property ProductVideoStatus $status
 * @property ProductVideoReview $review_status Admin's review (V2); customers see only approved, ready videos
 * @property string|null $review_reason Why admin rejected it, shown to the seller
 * @property CarbonImmutable|null $reviewed_at
 * @property int|null $reviewed_by_admin_id
 * @property string|null $original_path On the private local disk until processed
 * @property string|null $path The converted MP4 on the video disk
 * @property string|null $poster_path
 * @property int|null $duration_ms
 * @property int|null $width
 * @property int|null $height
 * @property int|null $size_bytes
 * @property string|null $error Why processing failed, in words the seller can act on
 * @property CarbonImmutable|null $processed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Product $product
 * @property-read SellerProfile|null $sellerProfile
 * @property-read Admin|null $reviewer
 * @property-read Collection<int, VideoLike> $likes
 * @property-read Collection<int, VideoShare> $shares
 * @property-read Collection<int, VideoComment> $comments
 */
class ProductVideo extends Model
{
    /**
     * Checked on the server as soon as the file arrives: a real MP4, MOV or WebM video within the size limit.
     *
     * @return list<string>
     */
    public static function uploadRules(): array
    {
        return [
            'file',
            'mimes:mp4,mov,webm',
            'mimetypes:video/mp4,video/quicktime,video/webm',
            'max:'.(self::maxUploadMb() * 1024),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function uploadMessages(): array
    {
        return [
            'file' => 'The video could not be uploaded. Try again.',
            'mimes' => 'The video must be an MP4, MOV or WebM file.',
            'mimetypes' => 'The video must be an MP4, MOV or WebM file.',
            'max' => 'The video must be '.self::maxUploadMb().' MB or smaller.',
        ];
    }

    public static function maxUploadMb(): int
    {
        return (int) config('catalog.videos.max_upload_mb', 100);
    }

    public static function disk(): string
    {
        return (string) config('catalog.videos.disk', 'public');
    }

    protected $fillable = [
        'product_id',
        'seller_profile_id',
        'status',
        'review_status',
        'review_reason',
        'reviewed_at',
        'reviewed_by_admin_id',
        'original_path',
        'path',
        'poster_path',
        'duration_ms',
        'width',
        'height',
        'size_bytes',
        'error',
        'processed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ProductVideoStatus::class,
            'review_status' => ProductVideoReview::class,
            'reviewed_at' => 'immutable_datetime',
            'duration_ms' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'size_bytes' => 'integer',
            'processed_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        // Rows also go when their product is deleted (database cascade); files are removed whenever a row is
        static::deleted(function (ProductVideo $video) {
            $video->deleteFiles();
        });
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<SellerProfile, $this>
     */
    public function sellerProfile(): BelongsTo
    {
        return $this->belongsTo(SellerProfile::class);
    }

    /**
     * @return HasMany<VideoLike, $this>
     */
    public function likes(): HasMany
    {
        return $this->hasMany(VideoLike::class);
    }

    /**
     * @return HasMany<VideoShare, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(VideoShare::class);
    }

    /**
     * @return HasMany<VideoComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(VideoComment::class);
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by_admin_id');
    }

    /**
     * Converted and waiting for admin.
     *
     * @param  Builder<ProductVideo>  $query
     */
    public function scopeAwaitingReview(Builder $query): void
    {
        $query->where('status', ProductVideoStatus::Ready)->where('review_status', ProductVideoReview::Pending);
    }

    /**
     * What customers may see: converted and approved.
     *
     * @param  Builder<ProductVideo>  $query
     */
    public function scopeShown(Builder $query): void
    {
        $query->where('status', ProductVideoStatus::Ready)->whereNotNull('path')->where('review_status', ProductVideoReview::Approved);
    }

    public function isReady(): bool
    {
        return $this->status === ProductVideoStatus::Ready && $this->path !== null;
    }

    public function isApproved(): bool
    {
        return $this->review_status === ProductVideoReview::Approved;
    }

    /**
     * ISO 8601 length for structured data: "PT20S", "PT1M5S".
     */
    public function isoDuration(): ?string
    {
        if ($this->duration_ms === null) {
            return null;
        }
        $seconds = max(1, (int) round($this->duration_ms / 1000));

        return 'PT'.(intdiv($seconds, 60) > 0 ? intdiv($seconds, 60).'M' : '').($seconds % 60 > 0 ? ($seconds % 60).'S' : '');
    }

    public function url(): ?string
    {
        return $this->path ? Storage::disk(self::disk())->url($this->path) : null;
    }

    public function posterUrl(): ?string
    {
        return $this->poster_path ? Storage::disk(self::disk())->url($this->poster_path) : null;
    }

    /**
     * "0:42"
     */
    public function durationLabel(): ?string
    {
        if ($this->duration_ms === null) {
            return null;
        }

        $seconds = (int) round($this->duration_ms / 1000);

        return intdiv($seconds, 60).':'.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    public function deleteFiles(): void
    {
        $disk = Storage::disk(self::disk());
        foreach (array_filter([$this->path, $this->poster_path]) as $file) {
            $disk->delete($file);
        }

        if ($this->original_path) {
            Storage::disk('local')->delete($this->original_path);
        }
    }
}
