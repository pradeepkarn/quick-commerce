<?php

namespace App\Catalog\Models;

use App\Catalog\Enums\VideoCommentStatus;
use App\Models\Admin;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A signed-in customer's comment on a reel; shown to everyone once admin approves it.
 *
 * @property int $id
 * @property int $product_video_id
 * @property int $user_id
 * @property string $body
 * @property VideoCommentStatus $status
 * @property CarbonImmutable|null $reviewed_at
 * @property int|null $reviewed_by_admin_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ProductVideo $video
 * @property-read User $user
 * @property-read Admin|null $reviewer
 */
class VideoComment extends Model
{
    protected $fillable = ['product_video_id', 'user_id', 'body', 'status', 'reviewed_at', 'reviewed_by_admin_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => VideoCommentStatus::class,
            'reviewed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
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

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by_admin_id');
    }

    /**
     * How the writer is shown to others: first name and last initial ("Pradeep K.").
     */
    public function authorName(): string
    {
        $parts = preg_split('/\s+/', trim((string) $this->user->name)) ?: [];
        $first = $parts[0] ?? '';
        if ($first === '') {
            return 'Customer';
        }
        $last = count($parts) > 1 ? ' '.Str::upper(Str::substr((string) end($parts), 0, 1)).'.' : '';

        return Str::ucfirst($first).$last;
    }
}
