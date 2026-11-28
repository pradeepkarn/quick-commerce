<?php

namespace App\Ai\Models;

use App\Models\Product;
use App\Models\SellerProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One AI request made for a seller or staff. Only succeeded ones count towards the limits. Every answer is kept in
 * `response`. One that never reached anyone (`delivered_at` empty, e.g. it came back after the page stopped waiting)
 * answers the same question (`input_key`) again instead of paying again.
 *
 * @property int $id
 * @property int|null $seller_profile_id
 * @property int|null $admin_id
 * @property int|null $product_id
 * @property string $feature
 * @property string|null $model
 * @property string|null $input_key sha256 of the exact question
 * @property string|null $seller_note What the seller told AI about the photos (App\Ai\Support\SellerNote)
 * @property string $status
 * @property string|null $error
 * @property array<mixed>|null $response The provider's answer, as it arrived
 * @property Carbon|null $delivered_at When the answer reached the person who asked
 * @property int|null $duration_ms
 * @property Carbon $created_at
 */
class AiRequest extends Model
{
    public const UPDATED_AT = null;

    public const FEATURE_PRODUCT_COPY = 'product_copy';

    public const FEATURE_CATEGORY_SUGGEST = 'category_suggest';

    public const FEATURE_BLOG_DRAFT = 'blog_draft';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    /** Answered from a saved, never-delivered answer to the same question: free, and not counted towards any limit */
    public const REUSED = 'reused';

    protected $fillable = ['seller_profile_id', 'admin_id', 'product_id', 'feature', 'model', 'input_key', 'seller_note', 'status', 'error', 'response', 'delivered_at', 'duration_ms'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'response' => 'array', 'delivered_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<SellerProfile, $this>
     */
    public function sellerProfile(): BelongsTo
    {
        return $this->belongsTo(SellerProfile::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
