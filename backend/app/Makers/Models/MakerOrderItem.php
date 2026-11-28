<?php

namespace App\Makers\Models;

use App\Orders\Models\OrderItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What one order line owes its maker, fixed when the order was placed (docs/prompts/artisan-makers.md, A2): a later
 * price or rate change never touches it. A3 builds the purchase order and the payment from these.
 *
 * @property int $id
 * @property int $order_item_id
 * @property int $maker_id
 * @property string|null $tax_model
 * @property int $qty
 * @property int $unit_price_paise
 * @property int $unit_payout_paise
 * @property array<string, mixed> $breakdown
 * @property Carbon $created_at
 * @property-read Maker $maker
 * @property-read OrderItem $orderItem
 */
class MakerOrderItem extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['order_item_id', 'maker_id', 'tax_model', 'qty', 'unit_price_paise', 'unit_payout_paise', 'breakdown'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['breakdown' => 'array', 'created_at' => 'datetime', 'qty' => 'integer', 'unit_price_paise' => 'integer', 'unit_payout_paise' => 'integer'];
    }

    /**
     * @return BelongsTo<Maker, $this>
     */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(Maker::class);
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
