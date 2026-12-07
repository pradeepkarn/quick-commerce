<?php

namespace App\Catalog\Models;

use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One AI read of pack photos (Snap to add). Kept for the spend report and so the product the seller then creates
 * takes these photos and its declaration starts from what the pack says.
 *
 * @property int $id
 * @property int|null $seller_profile_id Null for admin test reads
 * @property int|null $user_id The seller staff member who read it
 * @property int|null $admin_id The admin who ran a test read
 * @property string $source seller_app or admin_test
 * @property string $provider
 * @property string $model
 * @property string $status read or failed
 * @property list<string>|null $photo_paths On the public disk; emptied when unused photos are pruned
 * @property array<string, array{value: string|int|float|null, sure: bool}>|null $fields
 * @property int $input_tokens
 * @property int $output_tokens Includes thinking tokens, billed as output
 * @property int|null $cost_micro_usd Millionths of a US dollar; null when the model has no price in config
 * @property string|null $error
 * @property int|null $product_id The product made from this read
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class PackRead extends Model
{
    public const SOURCE_SELLER_APP = 'seller_app';

    public const SOURCE_ADMIN_TEST = 'admin_test';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'photo_paths' => 'array',
            'fields' => 'array',
        ];
    }

    /** @return BelongsTo<SellerProfile, $this> */
    public function sellerProfile(): BelongsTo
    {
        return $this->belongsTo(SellerProfile::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** A field's value as text, or null when the pack did not show it. */
    public function field(string $name): ?string
    {
        $value = $this->fields[$name]['value'] ?? null;

        return $value === null || $value === '' ? null : (string) $value;
    }
}
