<?php

namespace App\Makers\Models;

use App\Models\Listing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A listing of the house seller (Origin Items) that a maker supplies (docs/prompts/artisan-makers.md, A2). The
 * customer buys from Khilauna; the maker is who we buy it from.
 *
 * @property int $id
 * @property int $listing_id
 * @property int $maker_id
 * @property Carbon|null $made_by_hand_declared_at
 * @property int|null $declared_by_admin_id
 * @property Carbon|null $approved_at the "Handmade by …" badge shows only once approved
 * @property int|null $approved_by_admin_id
 * @property int|null $agreed_payout_paise what the maker gets for each piece, agreed on their own page (A4b)
 * @property-read Maker $maker
 * @property-read Listing $listing
 */
class MakerListing extends Model
{
    protected $fillable = ['listing_id', 'maker_id', 'made_by_hand_declared_at', 'declared_by_admin_id', 'approved_at', 'approved_by_admin_id', 'agreed_payout_paise'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['made_by_hand_declared_at' => 'datetime', 'approved_at' => 'datetime', 'agreed_payout_paise' => 'integer'];
    }

    /**
     * @return BelongsTo<Maker, $this>
     */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(Maker::class);
    }

    /**
     * @return BelongsTo<Listing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }
}
