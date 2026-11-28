<?php

namespace App\Models;

use App\Enums\ProductImageStatus;
use App\Jobs\ResizeProductImageJob;
use App\Services\ProductImageResizer;
use Database\Factories\ProductImageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $product_id
 * @property int|null $product_variant_id
 * @property string $path
 * @property int|null $width
 * @property int|null $height
 * @property list<int>|null $resized_widths
 * @property int $sort_order
 * @property bool $is_primary
 * @property ProductImageStatus $status
 * @property Product $product
 * @property ProductVariant|null $variant
 */
class ProductImage extends Model
{
    /** @use HasFactory<ProductImageFactory> */
    use HasFactory;

    /**
     * Seller photo uploads, checked on the server: a real JPEG, PNG or WebP up to 10 MB. Without this an HTML or SVG
     * file renamed to .jpg would be stored as .html/.svg on the public disk and run scripts on the site's own domain.
     */
    public const UPLOAD_RULES = ['image', 'mimes:jpg,jpeg,png,webp', 'max:10240'];

    public const UPLOAD_MESSAGES = [
        'image' => 'Each photo must be a JPG, PNG or WebP image.',
        'mimes' => 'Each photo must be a JPG, PNG or WebP image.',
        'max' => 'Each photo must be 10 MB or smaller.',
    ];

    protected $fillable = [
        'product_id',
        'product_variant_id',
        'path',
        'sort_order',
        'is_primary',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'sort_order' => 'integer',
            'status' => ProductImageStatus::class,
            'width' => 'integer',
            'height' => 'integer',
            'resized_widths' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (ProductImage $image) {
            ResizeProductImageJob::dispatch($image->id)->afterCommit();
        });

        static::deleted(function (ProductImage $image) {
            app(ProductImageResizer::class)->deleteResized($image);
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
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /**
     * The original upload, or with $width the smallest resized WebP at least that wide (the largest one when
     * none is). Falls back to the original until the resized copies exist.
     */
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

    /**
     * "url 320w, url 640w, ..." for the resized copies, or null until they exist.
     */
    public function srcset(): ?string
    {
        $widths = $this->resized_widths ?? [];

        if (! $this->path || $widths === []) {
            return null;
        }

        sort($widths);

        return collect($widths)
            ->map(fn (int $w) => asset('storage/'.ProductImageResizer::resizedPath(ltrim($this->path, '/'), $w))." {$w}w")
            ->implode(', ');
    }
}
