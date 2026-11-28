<?php

namespace App\Makers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A maker changing what they get for a product already on sale (docs/prompts/artisan-makers.md, A4b). A lower payout
 * (up to 30% lower) is applied at once; a higher one, or a bigger change, waits for the owner.
 *
 * @property int $id
 * @property int $maker_listing_id
 * @property int $maker_id
 * @property int $old_payout_paise
 * @property int $new_payout_paise
 * @property int $old_price_paise
 * @property int $new_price_paise
 * @property string $status applied | waiting | approved | declined
 * @property int|null $decided_by_admin_id
 * @property Carbon|null $decided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read MakerListing $makerListing
 * @property-read Maker $maker
 */
class MakerPayoutChange extends Model
{
    public const APPLIED = 'applied';

    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    /** A lower payout up to this much below the current one is applied without the owner */
    public const MAX_DROP_PERCENT = 30;

    /** Price changes a maker may make on one product in a day, after it is live (owner, 2026-11-25) */
    public const MAX_PER_DAY = 2;

    protected $fillable = [
        'maker_listing_id', 'maker_id', 'old_payout_paise', 'new_payout_paise', 'old_price_paise', 'new_price_paise',
        'status', 'decided_by_admin_id', 'decided_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'old_payout_paise' => 'integer',
            'new_payout_paise' => 'integer',
            'old_price_paise' => 'integer',
            'new_price_paise' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<MakerListing, $this>
     */
    public function makerListing(): BelongsTo
    {
        return $this->belongsTo(MakerListing::class);
    }

    /**
     * @return BelongsTo<Maker, $this>
     */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(Maker::class);
    }
}
