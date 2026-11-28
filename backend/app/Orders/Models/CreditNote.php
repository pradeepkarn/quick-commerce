<?php

namespace App\Orders\Models;

use App\Orders\Enums\CreditNoteReason;
use App\Shared\Concerns\ExcludesHiddenOrders;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A GST credit note (Section 34) the seller issues against their invoice. Amounts in paise, GST-inclusive total.
 *
 * @property string $id
 * @property string $credit_note_number
 * @property Carbon $credit_note_date
 * @property string $financial_year
 * @property string $seller_order_id
 * @property string $order_id
 * @property int $seller_profile_id
 * @property string $invoice_number
 * @property Carbon|null $invoice_date
 * @property CreditNoteReason $reason
 * @property string $source_type
 * @property string $source_id
 * @property string $place_of_supply
 * @property bool $is_inter_state
 * @property int $taxable_paise
 * @property int $gst_paise
 * @property int $total_paise
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, CreditNoteItem> $items
 * @property-read SellerOrder $sellerOrder
 */
class CreditNote extends Model
{
    use ExcludesHiddenOrders;

    /** Test and archived orders are hidden from everyone but admin (docs/prompts/order-admin-actions.md). */
    public const HIDDEN_ORDER_LINK = 'seller_order_id';

    use HasUlids;

    public const SOURCE_REFUND = 'customer_refund';

    public const SOURCE_STATUS = 'seller_order_status';

    protected $table = 'credit_notes';

    protected $fillable = [
        'credit_note_number',
        'credit_note_date',
        'financial_year',
        'seller_order_id',
        'order_id',
        'seller_profile_id',
        'invoice_number',
        'invoice_date',
        'reason',
        'source_type',
        'source_id',
        'place_of_supply',
        'is_inter_state',
        'taxable_paise',
        'gst_paise',
        'total_paise',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credit_note_date' => 'date',
            'invoice_date' => 'date',
            'seller_profile_id' => 'integer',
            'reason' => CreditNoteReason::class,
            'is_inter_state' => 'boolean',
            'taxable_paise' => 'integer',
            'gst_paise' => 'integer',
            'total_paise' => 'integer',
        ];
    }

    /**
     * @return HasMany<CreditNoteItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(CreditNoteItem::class);
    }

    /**
     * @return BelongsTo<SellerOrder, $this>
     */
    public function sellerOrder(): BelongsTo
    {
        return $this->belongsTo(SellerOrder::class);
    }

    /**
     * CGST and SGST each take half the GST on a sale within one state (SGST gets the odd paisa); IGST takes all of
     * it between states.
     *
     * @return array{cgst: int, sgst: int, igst: int}
     */
    public function taxSplit(): array
    {
        if ($this->is_inter_state) {
            return ['cgst' => 0, 'sgst' => 0, 'igst' => $this->gst_paise];
        }

        $cgst = intdiv($this->gst_paise, 2);

        return ['cgst' => $cgst, 'sgst' => $this->gst_paise - $cgst, 'igst' => 0];
    }
}
