<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $customer_cart_id
 * @property int $product_variant_id
 * @property int $qty
 * @property ProductVariant $variant
 */
class CustomerCartItem extends Model
{
    protected $fillable = [
        'customer_cart_id',
        'product_variant_id',
        'qty',
    ];

    /** @return BelongsTo<CustomerCart, $this> */
    public function cart(): BelongsTo
    {
        return $this->belongsTo(CustomerCart::class, 'customer_cart_id');
    }

    /** @return BelongsTo<ProductVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
