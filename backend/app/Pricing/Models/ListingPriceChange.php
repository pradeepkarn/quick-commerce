<?php

namespace App\Pricing\Models;

use App\Stores\Tenancy\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One change of a listing's customer price (docs/prompts/settlement-pricing.md). Money in paise.
 *
 * @property int $id
 * @property int $listing_id
 * @property int $old_price_paise
 * @property int $new_price_paise
 * @property int|null $settlement_paise
 * @property int|null $shipping_paise
 * @property string $source seller | system
 * @property string|null $note
 * @property int|null $actor_id
 * @property Carbon|null $created_at
 */
class ListingPriceChange extends Model
{
    use BelongsToMerchant;

    public const SELLER = 'seller';

    public const SYSTEM = 'system';

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = ['listing_id', 'old_price_paise', 'new_price_paise', 'settlement_paise', 'shipping_paise', 'source', 'note', 'actor_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'old_price_paise' => 'integer',
            'new_price_paise' => 'integer',
            'settlement_paise' => 'integer',
            'shipping_paise' => 'integer',
            'actor_id' => 'integer',
        ];
    }
}
