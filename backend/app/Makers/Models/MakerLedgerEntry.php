<?php

namespace App\Makers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of a maker's account (docs/prompts/artisan-makers.md, A3): a purchase (+, held until the customer's return
 * window closes, never past the 44-day cap), a purchase return (−, a debit note), or a payment (−, with the UTR).
 *
 * @property int $id
 * @property int $maker_id
 * @property string $type purchase | purchase_return | payment
 * @property int $amount_paise
 * @property int|null $purchase_order_id
 * @property int|null $purchase_order_line_id
 * @property string|null $status purchases: on_hold | due
 * @property Carbon|null $due_at
 * @property Carbon|null $cap_at
 * @property string|null $document_number DN-2026-0001
 * @property string|null $utr
 * @property Carbon|null $paid_on
 * @property string|null $note
 * @property int|null $recorded_by_admin_id
 * @property Carbon|null $created_at
 * @property-read Maker $maker
 * @property-read MakerPurchaseOrder|null $purchaseOrder
 * @property-read MakerPurchaseOrderLine|null $line
 */
class MakerLedgerEntry extends Model
{
    public const PURCHASE = 'purchase';

    public const PURCHASE_RETURN = 'purchase_return';

    public const PAYMENT = 'payment';

    public const ON_HOLD = 'on_hold';

    public const DUE = 'due';

    /** Payment never later than this many days after the goods reached us (MSME 45-day rule, income tax 43B(h)) */
    public const CAP_DAYS = 44;

    protected $fillable = [
        'maker_id', 'type', 'amount_paise', 'purchase_order_id', 'purchase_order_line_id', 'status', 'due_at', 'cap_at',
        'document_number', 'utr', 'paid_on', 'note', 'recorded_by_admin_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount_paise' => 'integer', 'due_at' => 'datetime', 'cap_at' => 'datetime', 'paid_on' => 'date'];
    }

    /**
     * @return BelongsTo<Maker, $this>
     */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(Maker::class);
    }

    /**
     * @return BelongsTo<MakerPurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(MakerPurchaseOrder::class);
    }

    /**
     * @return BelongsTo<MakerPurchaseOrderLine, $this>
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(MakerPurchaseOrderLine::class, 'purchase_order_line_id');
    }
}
