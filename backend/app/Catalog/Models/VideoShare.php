<?php

namespace App\Catalog\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reel shared: where to (device sheet, WhatsApp, ...), and the customer when signed in. Nothing about a guest.
 *
 * @property int $id
 * @property int $product_video_id
 * @property int|null $user_id
 * @property string $medium
 * @property CarbonImmutable|null $created_at
 * @property-read ProductVideo $video
 */
class VideoShare extends Model
{
    public const UPDATED_AT = null;

    public const MEDIUMS = ['device' => 'Phone share', 'whatsapp' => 'WhatsApp', 'facebook' => 'Facebook', 'x' => 'X', 'email' => 'Email', 'copy' => 'Copy link'];

    protected $fillable = ['product_video_id', 'user_id', 'medium'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<ProductVideo, $this>
     */
    public function video(): BelongsTo
    {
        return $this->belongsTo(ProductVideo::class, 'product_video_id');
    }
}
