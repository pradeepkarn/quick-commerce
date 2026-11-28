<?php

namespace App\Orders\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $credit_note_id
 * @property int|null $order_item_id null for the delivery charge line
 * @property int $units
 * @property string|null $hsn_code
 * @property float $gst_rate
 * @property int $taxable_paise
 * @property int $gst_paise
 * @property int $total_paise
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read OrderItem|null $orderItem
 */
class CreditNoteItem extends Model
{
    protected $table = 'credit_note_items';

    protected $fillable = [
        'credit_note_id',
        'order_item_id',
        'units',
        'hsn_code',
        'gst_rate',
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
            'order_item_id' => 'integer',
            'units' => 'integer',
            'gst_rate' => 'float',
            'taxable_paise' => 'integer',
            'gst_paise' => 'integer',
            'total_paise' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
