<?php

namespace App\Models;

use App\Stores\Tenancy\BelongsToMerchant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A seller's GST credit note to the customer, against its goods invoice, for items refunded after delivery. Saved
 * as issued; never recalculated.
 *
 * @property string $id
 * @property string $refund_id
 * @property string $invoice_id the goods invoice it reduces
 * @property string $customer_order_id
 * @property int $seller_profile_id
 * @property string $series
 * @property string $credit_note_number
 * @property CarbonInterface $credit_note_date
 * @property array{legal_name: string, gstin: string|null, address: string, state: string} $supplier
 * @property array{name: string, lines: list<string>, state: string} $recipient
 * @property list<array{description: string, detail: string|null, code: string|null, qty: int|null, rate: float, taxable: int, gst: int, total: int}> $lines
 * @property bool $inter_state
 * @property int $taxable_total
 * @property int $gst_total
 * @property int $total
 */
class CustomerOrderCreditNote extends Model
{
    use BelongsToMerchant, HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'credit_note_date' => 'date',
            'supplier' => 'array',
            'recipient' => 'array',
            'lines' => 'array',
            'inter_state' => 'boolean',
        ];
    }

    /** @return BelongsTo<CustomerOrderRefund, $this> */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(CustomerOrderRefund::class, 'refund_id');
    }

    /** @return BelongsTo<CustomerOrderInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(CustomerOrderInvoice::class, 'invoice_id');
    }
}
