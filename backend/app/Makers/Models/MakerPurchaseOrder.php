<?php

namespace App\Makers\Models;

use App\Orders\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What Khilauna asks a maker to make and send to Faridabad (docs/prompts/artisan-makers.md, A3). Raised for a
 * customer order, or for stock.
 *
 * @property int $id
 * @property string $number MPO-2026-0001
 * @property int $maker_id
 * @property string $status raised | in_production | dispatched | received | qc_passed | qc_failed | cancelled
 * @property string|null $order_id null = for stock
 * @property int $total_paise
 * @property Carbon|null $dispatched_at
 * @property Carbon|null $received_at
 * @property Carbon|null $qc_at
 * @property string|null $qc_note
 * @property string|null $voucher_number PV-2026-0001
 * @property Carbon|null $cancelled_at
 * @property int|null $created_by_admin_id
 * @property string|null $courier_name A4c: typed by the maker when they send it
 * @property string|null $tracking_number
 * @property string|null $updated_by maker | admin: who marked it being made or sent
 * @property string|null $seller_order_id A5c: the customer's package the maker packs and hands to the courier
 * @property bool $ships_direct A5c: shipped from the maker to the customer (no receiving or QC at the seller)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Maker $maker
 * @property-read Collection<int, MakerPurchaseOrderLine> $lines
 */
class MakerPurchaseOrder extends Model
{
    public const STATUSES = [
        'raised' => 'Raised',
        'in_production' => 'Being made',
        'dispatched' => 'Sent to Faridabad',
        'received' => 'Received',
        'qc_passed' => 'QC passed (bought)',
        'qc_failed' => 'QC failed',
        'cancelled' => 'Cancelled',
    ];

    /** Which status may follow which */
    public const NEXT = [
        'raised' => ['in_production', 'dispatched', 'received', 'cancelled'],
        'in_production' => ['dispatched', 'received', 'cancelled'],
        'dispatched' => ['received'],
        'received' => ['qc_passed', 'qc_failed'],
    ];

    protected $fillable = [
        'number', 'maker_id', 'status', 'order_id', 'total_paise', 'dispatched_at', 'received_at', 'qc_at', 'qc_note',
        'voucher_number', 'cancelled_at', 'created_by_admin_id', 'courier_name', 'tracking_number', 'updated_by', 'seller_order_id', 'ships_direct',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_paise' => 'integer',
            'ships_direct' => 'boolean',
            'dispatched_at' => 'datetime',
            'received_at' => 'datetime',
            'qc_at' => 'datetime',
            'cancelled_at' => 'datetime',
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
     * @return HasMany<MakerPurchaseOrderLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(MakerPurchaseOrderLine::class, 'purchase_order_id');
    }

    public function order(): ?Order
    {
        return $this->order_id !== null ? Order::includingHiddenOrders()->find($this->order_id) : null;
    }

    /** The maker's open steps: they may mark these themselves on their page (A4c). */
    public const MAKER_OPEN = ['raised', 'in_production'];

    /**
     * When the maker should send it: raised + the longest "days to make one" they gave for its products (A4b), or a
     * week when none is known.
     */
    public function sendBy(): CarbonInterface
    {
        $listingIds = $this->lines->pluck('listing_id')->filter()->all();
        $days = $listingIds === [] ? null : MakerSubmission::query()
            ->whereIn('maker_listing_id', MakerListing::whereIn('listing_id', $listingIds)->select('id'))
            ->max('days_to_make');

        return ($this->created_at ?? now())->toImmutable()->addDays(max(1, (int) ($days ?? 7)));
    }

    public function canMoveTo(string $status): bool
    {
        return in_array($status, self::NEXT[$this->status] ?? [], true);
    }
}
