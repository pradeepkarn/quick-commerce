<?php

namespace App\Makers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One product on a maker purchase order (docs/prompts/artisan-makers.md, A3).
 *
 * @property int $id
 * @property int $purchase_order_id
 * @property int|null $maker_order_item_id the customer's order line it is for; null = stock
 * @property int|null $listing_id
 * @property string $title
 * @property int $qty
 * @property int $returned_qty
 * @property int $unit_payout_paise
 * @property-read MakerPurchaseOrder $purchaseOrder
 * @property-read MakerOrderItem|null $makerOrderItem
 */
class MakerPurchaseOrderLine extends Model
{
    protected $fillable = ['purchase_order_id', 'maker_order_item_id', 'listing_id', 'title', 'qty', 'returned_qty', 'unit_payout_paise'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['qty' => 'integer', 'returned_qty' => 'integer', 'unit_payout_paise' => 'integer'];
    }

    /**
     * @return BelongsTo<MakerPurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(MakerPurchaseOrder::class, 'purchase_order_id');
    }

    /**
     * @return BelongsTo<MakerOrderItem, $this>
     */
    public function makerOrderItem(): BelongsTo
    {
        return $this->belongsTo(MakerOrderItem::class);
    }

    public function totalPaise(): int
    {
        return $this->qty * $this->unit_payout_paise;
    }
}
