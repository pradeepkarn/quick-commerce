<?php

namespace App\Models;

use App\Stores\Tenancy\BelongsToMerchant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A GST tax invoice for an app order: a seller's goods, or the platform's fees. Saved as issued; never recalculated.
 *
 * @property string $id
 * @property string $customer_order_id
 * @property string $kind goods | fees
 * @property int|null $seller_profile_id
 * @property string $series
 * @property string $invoice_number
 * @property CarbonInterface $invoice_date
 * @property array{legal_name: string, gstin: string|null, address: string, state: string} $supplier
 * @property array{name: string, lines: list<string>, state: string} $recipient
 * @property list<array{description: string, detail: string|null, code: string|null, qty: int|null, rate: float, taxable: int, gst: int, total: int}> $lines
 * @property bool $inter_state
 * @property int $taxable_total
 * @property int $gst_total
 * @property int $total
 */
class CustomerOrderInvoice extends Model
{
    use BelongsToMerchant, HasUlids;

    public const KIND_GOODS = 'goods';

    public const KIND_FEES = 'fees';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'supplier' => 'array',
            'recipient' => 'array',
            'lines' => 'array',
            'inter_state' => 'boolean',
        ];
    }

    /** @return BelongsTo<CustomerOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(CustomerOrder::class, 'customer_order_id');
    }
}
