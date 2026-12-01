<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an app order, with the product and size as the customer saw them when ordering.
 *
 * @property int $id
 * @property string $customer_order_id
 * @property int $product_id
 * @property int $product_variant_id
 * @property int $listing_id
 * @property int $qty
 * @property int $unit_price paise
 * @property int $unit_mrp paise
 * @property int $line_total paise
 * @property int $line_mrp paise
 * @property array<string, mixed> $product_snapshot
 * @property array<string, mixed> $variant_snapshot
 */
class CustomerOrderItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'product_snapshot' => 'array',
            'variant_snapshot' => 'array',
        ];
    }

    /** @return BelongsTo<Listing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    /** @return BelongsTo<CustomerOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(CustomerOrder::class, 'customer_order_id');
    }
}
