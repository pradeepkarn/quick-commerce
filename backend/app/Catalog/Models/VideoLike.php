<?php

namespace App\Catalog\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A like on a reel: a signed-in customer's (user_id) or a guest's for the session (guest_token).
 *
 * @property int $id
 * @property int $product_video_id
 * @property int|null $user_id
 * @property string|null $guest_token
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ProductVideo $video
 * @property-read User|null $user
 */
class VideoLike extends Model
{
    protected $fillable = ['product_video_id', 'user_id', 'guest_token'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<ProductVideo, $this>
     */
    public function video(): BelongsTo
    {
        return $this->belongsTo(ProductVideo::class, 'product_video_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
