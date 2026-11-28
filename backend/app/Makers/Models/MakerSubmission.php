<?php

namespace App\Makers\Models;

use App\Makers\PayoutCalculator;
use App\Models\Product;
use App\Models\Vertical;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A product a maker adds on their own page (docs/prompts/artisan-makers.md, A4b), with what they want to be paid. The
 * maker can change it while it is a draft or changes are asked; admin reviews it and sets the market price; the maker
 * accepts the market price or keeps theirs; approving it makes a product of the house seller.
 *
 * @property int $id
 * @property int $maker_id
 * @property string $status draft | submitted | changes_requested | priced | answered | sent_to_seller | approved | rejected
 * @property string|null $title
 * @property string|null $description
 * @property string|null $size
 * @property string|null $material
 * @property int|null $weight_grams
 * @property int|null $box_length_cm
 * @property int|null $box_width_cm
 * @property int|null $box_height_cm
 * @property int|null $vertical_id
 * @property int|null $pieces_per_month
 * @property int|null $days_to_make
 * @property Carbon|null $made_by_hand_declared_at
 * @property int|null $asked_payout_paise
 * @property list<string>|null $photos paths on the private disk
 * @property Carbon|null $submitted_at
 * @property int|null $market_price_paise
 * @property string|null $review_note
 * @property int|null $reviewed_by_admin_id
 * @property Carbon|null $reviewed_at
 * @property string|null $maker_choice market | own
 * @property Carbon|null $answered_at
 * @property int|null $product_id
 * @property int|null $maker_listing_id
 * @property Carbon|null $approved_at
 * @property Carbon|null $edited_after_send_at
 * @property Carbon|null $edit_unlocked_at admin opened a live product for the maker to change
 * @property int|null $edit_unlocked_by_admin_id
 * @property string|null $edit_unlock_note
 * @property Carbon|null $photos_changed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Maker $maker
 * @property-read Vertical|null $vertical
 * @property-read Product|null $product
 * @property-read MakerListing|null $makerListing
 */
class MakerSubmission extends Model
{
    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    public const CHANGES_REQUESTED = 'changes_requested';

    public const PRICED = 'priced';

    public const ANSWERED = 'answered';

    /** A5a: approved by admin and made a draft in the seller's account; live once the seller's QC is approved */
    public const SENT_TO_SELLER = 'sent_to_seller';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const STATUSES = [
        self::DRAFT => 'Draft',
        self::SUBMITTED => 'Sent for review',
        self::CHANGES_REQUESTED => 'Changes asked',
        self::PRICED => 'Market price set, waiting for the maker',
        self::ANSWERED => 'Maker answered',
        self::SENT_TO_SELLER => 'With the seller (draft, then product QC)',
        self::APPROVED => 'Approved',
        self::REJECTED => 'Not accepted',
    ];

    /** The maker may change everything only in these */
    public const EDITABLE = [self::DRAFT, self::CHANGES_REQUESTED];

    public const MIN_PHOTOS = 3;

    public const MAX_PHOTOS = 8;

    protected $fillable = [
        'maker_id', 'status', 'title', 'description', 'size', 'material', 'weight_grams', 'box_length_cm', 'box_width_cm', 'box_height_cm', 'vertical_id',
        'pieces_per_month', 'days_to_make', 'made_by_hand_declared_at', 'asked_payout_paise', 'photos', 'submitted_at',
        'market_price_paise', 'review_note', 'reviewed_by_admin_id', 'reviewed_at', 'maker_choice', 'answered_at',
        'product_id', 'maker_listing_id', 'approved_at',
        'edited_after_send_at', 'edit_unlocked_at', 'edit_unlocked_by_admin_id', 'edit_unlock_note', 'photos_changed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'photos' => 'array',
            'weight_grams' => 'integer',
            'box_length_cm' => 'integer',
            'box_width_cm' => 'integer',
            'box_height_cm' => 'integer',
            'pieces_per_month' => 'integer',
            'days_to_make' => 'integer',
            'asked_payout_paise' => 'integer',
            'market_price_paise' => 'integer',
            'made_by_hand_declared_at' => 'datetime',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'answered_at' => 'datetime',
            'approved_at' => 'datetime',
            'edited_after_send_at' => 'datetime',
            'edit_unlocked_at' => 'datetime',
            'photos_changed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Maker, $this>
     */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(Maker::class);
    }

    /**
     * @return BelongsTo<Vertical, $this>
     */
    public function vertical(): BelongsTo
    {
        return $this->belongsTo(Vertical::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<MakerListing, $this>
     */
    public function makerListing(): BelongsTo
    {
        return $this->belongsTo(MakerListing::class);
    }

    /** Sent, but not live yet: the maker can still change it (owner, 2026-11-25) */
    public const CHANGEABLE_BEFORE_LIVE = [self::SUBMITTED, self::PRICED, self::ANSWERED, self::SENT_TO_SELLER];

    /** Fields that move the price: changing one after Khilauna priced it sends it back for review */
    public const PRICE_FIELDS = ['weight_grams', 'box_length_cm', 'box_width_cm', 'box_height_cm', 'vertical_id', 'asked_payout_paise'];

    /** The maker can change it now: before it is live, or a live one admin opened for changes. */
    public function canEdit(): bool
    {
        return $this->editable()
            || in_array($this->status, self::CHANGEABLE_BEFORE_LIVE, true)
            || ($this->status === self::APPROVED && $this->edit_unlocked_at !== null);
    }

    /** Admin opened this live product for the maker to change */
    public function unlockedLive(): bool
    {
        return $this->status === self::APPROVED && $this->edit_unlocked_at !== null;
    }

    /**
     * Fields the maker may not change at this stage. Once it is a product the type stays (a new payout while it is with
     * the seller is a payout change, as on the on-sale page); once live, the payout, weight and box too (payout changes
     * go through the on-sale page).
     *
     * @return list<string>
     */
    public function lockedFields(): array
    {
        return match (true) {
            $this->status === self::SENT_TO_SELLER => ['vertical_id', 'made_by_hand'],
            $this->status === self::APPROVED => ['vertical_id', 'asked_payout_paise', 'made_by_hand', 'weight_grams', 'box_length_cm', 'box_width_cm', 'box_height_cm'],
            default => [],
        };
    }

    public function editable(): bool
    {
        return in_array($this->status, self::EDITABLE, true);
    }

    /** @return list<string> */
    public function photoList(): array
    {
        return $this->photos ?? [];
    }

    /**
     * The packed box in cm, or null when any side is missing.
     *
     * @return array{length: int, width: int, height: int}|null
     */
    public function boxCm(): ?array
    {
        $box = ['length' => (int) $this->box_length_cm, 'width' => (int) $this->box_width_cm, 'height' => (int) $this->box_height_cm];

        return min($box) > 0 ? $box : null;
    }

    /** What shipping is charged on (kg): the packed weight or the box size, whichever is more */
    public function chargedKg(): ?float
    {
        return PayoutCalculator::chargedKg($this->weight_grams !== null ? $this->weight_grams / 1000 : null, $this->boxCm());
    }
}
