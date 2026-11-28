<?php

namespace App\Wishlist;

use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A product a signed-in customer saved (docs/prompts/wishlist-share.md).
 *
 * @property int $id
 * @property int $user_id
 * @property int $product_id
 * @property CarbonImmutable|null $created_at
 * @property Product|null $product
 */
class WishlistItem extends Model
{
    protected $table = 'wishlist_items';

    protected $fillable = ['user_id', 'product_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
