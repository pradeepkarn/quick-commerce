<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money an admin gave back on a delivered app order for missing, damaged or wrong items. The seller pays: the items
 * come off their ledger as if never sold, and they issue a credit note against their goods invoice.
 *
 * @property string $id
 * @property string $customer_order_id
 * @property string|null $transaction_id the customer's refund (gateway or manual)
 * @property string $reason_code
 * @property string|null $note
 * @property int $amount paise paid back to the customer
 * @property list<array{order_item_id: int, seller_profile_id: int, qty: int, item_value: int, refund_amount: int}> $lines
 * @property int|null $created_by_admin_id
 * @property CarbonInterface|null $created_at
 */
class CustomerOrderRefund extends Model
{
    use HasUlids;

    public const REASONS = [
        'missing_item' => 'Item missing from the order',
        'damaged_item' => 'Item arrived damaged',
        'wrong_item' => 'Wrong item delivered',
        'expired_item' => 'Item expired or close to expiry',
        'quality_issue' => 'Quality issue',
        'other' => 'Other',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'lines' => 'array',
            'amount' => 'integer',
        ];
    }

    /** @return BelongsTo<CustomerOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(CustomerOrder::class, 'customer_order_id');
    }

    /** @return BelongsTo<CustomerOrderTransaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(CustomerOrderTransaction::class, 'transaction_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    /** @return HasMany<CustomerOrderCreditNote, $this> */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(CustomerOrderCreditNote::class, 'refund_id');
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason_code] ?? $this->reason_code;
    }
}
