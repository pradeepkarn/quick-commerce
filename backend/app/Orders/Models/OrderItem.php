<?php

namespace App\Orders\Models;

use App\Models\Listing;
use App\Models\ProductVariant;
use App\Shared\Concerns\ExcludesHiddenOrders;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property string $seller_order_id
 * @property int|null $listing_id
 * @property array<string, mixed>|null $personalisation the customer's details, see PersonalisationService
 * @property array<string, string|null>|null $declaration what the seller had declared when the order was placed, see DeclarationService
 * @property int|null $product_variant_id
 * @property string $title
 * @property string|null $variant_title
 * @property string $sku
 * @property string $upid
 * @property string|null $image_path
 * @property string $seller_name
 * @property int $unit_price
 * @property int $mrp
 * @property int $qty
 * @property int $line_total what the customer pays for the line
 * @property int $unit_logistics_paise the shipping inside each unit's price, Khilauna's (settlement pricing); 0 = all the seller's
 * @property string|null $hsn_code
 * @property float $gst_rate
 * @property int $gst_amount
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SellerOrder $sellerOrder
 * @property-read Listing|null $listing
 * @property-read ProductVariant|null $variant
 */
class OrderItem extends Model
{
    use ExcludesHiddenOrders;

    /** Test and archived orders are hidden from everyone but admin (docs/prompts/order-admin-actions.md). */
    public const HIDDEN_ORDER_LINK = 'seller_order_id';

    protected $table = 'order_items';

    protected $fillable = [
        'seller_order_id',
        'listing_id',
        'product_variant_id',
        'title',
        'variant_title',
        'sku',
        'upid',
        'image_path',
        'seller_name',
        'unit_price',
        'mrp',
        'qty',
        'line_total',
        'unit_logistics_paise',
        'coupon_discount_amount',
        'coupon_funded_by',
        'hsn_code',
        'gst_rate',
        'gst_amount',
        'personalisation',
        'declaration',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price' => 'integer',
            'personalisation' => 'array',
            'declaration' => 'array',
            'mrp' => 'integer',
            'qty' => 'integer',
            'line_total' => 'integer',
            'unit_logistics_paise' => 'integer',
            'coupon_discount_amount' => 'integer',
            'gst_rate' => 'float',
            'gst_amount' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SellerOrder, $this>
     */
    public function sellerOrder(): BelongsTo
    {
        return $this->belongsTo(SellerOrder::class, 'seller_order_id');
    }

    /**
     * @return BelongsTo<Listing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /**
     * Address of the product thumbnail saved with the order. New orders store a full address
     * (ProductImage::url()); older ones may store a path inside the public disk.
     */
    public function imageUrl(): ?string
    {
        $path = $this->image_path;
        if ($path === null || $path === '') {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, '/')) {
            return $path;
        }

        return Storage::url($path);
    }

    /**
     * What the seller invoiced for this line, GST included. A seller-funded coupon is a discount on the invoice and
     * lowers it (CGST Act s.15(3)); a platform-funded one does not, since the platform pays the seller that part.
     */
    public function invoicedTotalPaise(): int
    {
        // The shipping built into the price is Khilauna's supply, not the seller's (settlement pricing)
        $sellerPart = $this->sellerLineTotalPaise();

        return $this->sellerFundsCoupon()
            ? max(0, $sellerPart - (int) $this->coupon_discount_amount)
            : $sellerPart;
    }

    /** The seller's part of the line: the price less the shipping built into it (settlement pricing) */
    public function sellerLineTotalPaise(): int
    {
        return max(0, (int) $this->line_total - (int) $this->unit_logistics_paise * (int) $this->qty);
    }

    /** Khilauna's shipping part of the line (settlement pricing) */
    public function logisticsTotalPaise(): int
    {
        return (int) $this->line_total - $this->sellerLineTotalPaise();
    }

    /**
     * The GST inside invoicedTotalPaise().
     */
    public function invoicedGstPaise(): int
    {
        if (! $this->sellerFundsCoupon()) {
            return (int) $this->gst_amount;
        }

        $total = $this->invoicedTotalPaise();

        return (int) round($total - ($total / (1 + ((float) $this->gst_rate / 100))));
    }

    public function sellerFundsCoupon(): bool
    {
        return (int) $this->coupon_discount_amount > 0 && $this->coupon_funded_by === 'seller';
    }
}
