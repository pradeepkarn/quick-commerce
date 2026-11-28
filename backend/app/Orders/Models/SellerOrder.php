<?php

namespace App\Orders\Models;

use App\Models\SellerProfile;
use App\Orders\Data\SellerPickupSnapshot;
use App\Orders\Data\SellerSnapshot;
use App\Orders\Enums\SellerOrderStatus;
use App\Shared\Concerns\ExcludesHiddenOrders;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $order_id
 * @property int|null $seller_profile_id
 * @property string $seller_store_name
 * @property string|null $seller_gstin
 * @property string|null $seller_pickup_state
 * @property string|null $invoice_number
 * @property Carbon|null $invoice_date
 * @property array{legal_name: string, gstin: string|null, address: string, state: string|null}|null $invoice_supplier seller details when the invoice was issued
 * @property array<string, mixed>|null $seller_snapshot the seller's details when the order was placed (read with sellerSnapshot())
 * @property SellerOrderStatus $status
 * @property int $subtotal
 * @property int $discount_total
 * @property int $grand_total
 * @property int $delivery_fee what the customer paid for delivering this package (paise; in the order's grand total but not in this grand_total: see customerTotalPaise())
 * @property Carbon $placed_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $packed_at
 * @property Carbon|null $shipped_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $rto_delivered_at
 * @property string|null $replacement_of_return_request_id
 * @property int|null $expected_cod_amount_paise COD to collect when only some items were delivered; null = full grand_total
 * @property Carbon|null $cancelled_at
 * @property string|null $cancellation_reason
 * @property string|null $cancelled_by_type
 * @property int|null $cancelled_by_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order $order
 * @property-read SellerProfile|null $sellerProfile
 * @property-read Collection<int, OrderItem> $items
 * @property-read Collection<int, OrderStatusHistory> $statusHistories
 */
class SellerOrder extends Model
{
    use ExcludesHiddenOrders;

    /** Test and archived orders are hidden from everyone but admin (docs/prompts/order-admin-actions.md). */
    public const HIDDEN_ORDER_LINK = 'self';

    use HasUlids;

    protected $table = 'seller_orders';

    protected $fillable = [
        'id',
        'order_id',
        'seller_profile_id',
        'seller_store_name',
        'seller_gstin',
        'seller_pickup_state',
        'status',
        'subtotal',
        'discount_total',
        'coupon_discount_total',
        'grand_total',
        'delivery_fee',
        'placed_at',
        'confirmed_at',
        'packed_at',
        'shipped_at',
        'courier_name',
        'tracking_number',
        'delivered_at',
        'rto_delivered_at',
        'expected_cod_amount_paise',
        'replacement_of_return_request_id',
        'cancelled_at',
        'cancellation_reason',
        'cancelled_by_type',
        'cancelled_by_id',
        'invoice_number',
        'invoice_date',
        'invoice_supplier',
        'seller_snapshot',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SellerOrderStatus::class,
            'subtotal' => 'integer',
            'discount_total' => 'integer',
            'coupon_discount_total' => 'integer',
            'grand_total' => 'integer',
            'delivery_fee' => 'integer',
            'placed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'packed_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'rto_delivered_at' => 'datetime',
            'expected_cod_amount_paise' => 'integer',
            'cancelled_at' => 'datetime',
            'invoice_date' => 'date',
            'invoice_supplier' => 'array',
            'seller_snapshot' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * Packages a seller may see: not online orders still awaiting payment.
     *
     * @param  Builder<SellerOrder>  $query
     */
    #[Scope]
    protected function visibleToSeller(Builder $query): void
    {
        $query->where('status', '!=', SellerOrderStatus::PendingPayment->value);
    }

    /**
     * @return BelongsTo<SellerProfile, $this>
     */
    public function sellerProfile(): BelongsTo
    {
        return $this->belongsTo(SellerProfile::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'seller_order_id');
    }

    /**
     * @return HasMany<OrderStatusHistory, $this>
     */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class, 'seller_order_id');
    }

    /**
     * IGST when the supplier's state (from the invoice snapshot) differs from the delivery state; CGST + SGST when
     * they match. Used by invoices, credit notes and the GST reports so they always agree.
     */
    public function isInterStateSupply(): bool
    {
        $supplierState = (string) ($this->invoiceSupplier()['state'] ?? '');

        return mb_strtolower(trim($supplierState)) !== mb_strtolower(trim((string) $this->order->delivery_state));
    }

    /**
     * The seller as they were when this order was placed. Orders placed before snapshots existed are read from the
     * order's own columns, filled in from the seller's current profile.
     */
    public function sellerSnapshot(): SellerSnapshot
    {
        if (is_array($this->seller_snapshot) && $this->seller_snapshot !== []) {
            return SellerSnapshot::fromStorage($this->seller_snapshot);
        }

        $seller = $this->sellerProfile;
        $live = $seller ? SellerSnapshot::fromProfile($seller) : null;

        return new SellerSnapshot(
            sellerProfileId: (int) $this->seller_profile_id,
            storeName: (string) ($this->seller_store_name ?: $live?->storeName),
            storeSlug: $live?->storeSlug,
            legalName: $live?->legalName,
            businessType: $live?->businessType,
            gstin: $this->seller_gstin ?: $live?->gstin,
            pan: $live?->pan,
            email: $live?->email,
            phone: $live?->phone,
            pickup: $live
                ? new SellerPickupSnapshot($live->pickup->line1, $live->pickup->line2, $live->pickup->city, (string) ($this->seller_pickup_state ?: $live->pickup->state), $live->pickup->postalCode, $live->pickup->country)
                : new SellerPickupSnapshot('', null, '', (string) $this->seller_pickup_state, ''),
            takenAt: null,
        );
    }

    /**
     * The order's columns for a seller as they are now: the snapshot plus the copies kept for search and lists.
     *
     * @return array{seller_snapshot: array<string, mixed>, seller_store_name: string, seller_gstin: string|null, seller_pickup_state: string}
     */
    public static function sellerColumns(SellerSnapshot $snapshot): array
    {
        return [
            'seller_snapshot' => $snapshot->toStorage(),
            'seller_store_name' => $snapshot->storeName,
            'seller_gstin' => $snapshot->gstin,
            'seller_pickup_state' => $snapshot->pickup->state,
        ];
    }

    /**
     * What the customer pays for this package: its items plus delivery (docs/prompts/delivery-charges.md). COD is
     * collected at this amount.
     */
    public function customerTotalPaise(): int
    {
        return (int) $this->grand_total + (int) $this->delivery_fee;
    }

    /**
     * Delivery is part of the sale of the goods (a composite supply), so it is taxed like the principal item: the
     * highest GST rate in the package, with that item's HSN code.
     *
     * @return array{rate: float, hsn: string|null}
     */
    public function deliveryTax(): array
    {
        /** @var OrderItem|null $principal */
        $principal = $this->items->sortByDesc(fn (OrderItem $item) => [(float) $item->gst_rate, (int) $item->line_total])->first();
        if ($principal === null) {
            return ['rate' => 0.0, 'hsn' => null];
        }

        return ['rate' => (float) $principal->gst_rate, 'hsn' => $principal->hsn_code];
    }

    /** The GST inside a delivery amount (paise) at this package's delivery rate. */
    public function deliveryGstPaise(?int $amountPaise = null): int
    {
        $amount = $amountPaise ?? (int) $this->delivery_fee;
        $rate = $this->deliveryTax()['rate'];

        return (int) round($amount - ($amount / (1 + ($rate / 100))));
    }

    /**
     * The supplier printed on the invoice and its credit notes: the copy saved when the invoice was issued, else the
     * seller as they were when the order was placed.
     *
     * @return array{legal_name: string, gstin: string|null, address: string, state: string|null}
     */
    public function invoiceSupplier(): array
    {
        if (is_array($this->invoice_supplier)) {
            return $this->invoice_supplier;
        }

        return $this->sellerSnapshot()->supplier();
    }
}
