<?php

namespace App\Settlements\Models;

use App\Stores\Tenancy\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Khilauna's monthly GST tax invoice to a seller for its fees (docs/prompts/fee-invoices.md). Money in paise.
 *
 * @property int $id
 * @property string $invoice_number
 * @property string $financial_year
 * @property string $period YYYY-MM
 * @property Carbon $invoice_date
 * @property int $seller_profile_id
 * @property array{legal_name: string, gstin: string, address: string, state: string} $supplier
 * @property array{legal_name: string, gstin: string|null, address: string, state: string} $recipient
 * @property string $place_of_supply
 * @property bool $is_inter_state
 * @property list<array{key: string, label: string, sac: string, taxable: int, gst: int}> $lines
 * @property int $taxable_paise
 * @property int $gst_paise
 * @property int $total_paise
 * @property int $ledger_gst_paise
 */
class SellerFeeInvoice extends Model
{
    use BelongsToMerchant;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'invoice_number', 'financial_year', 'period', 'invoice_date', 'seller_profile_id', 'supplier', 'recipient',
        'place_of_supply', 'is_inter_state', 'lines', 'taxable_paise', 'gst_paise', 'total_paise', 'ledger_gst_paise',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'seller_profile_id' => 'integer',
            'supplier' => 'array',
            'recipient' => 'array',
            'is_inter_state' => 'boolean',
            'lines' => 'array',
            'taxable_paise' => 'integer',
            'gst_paise' => 'integer',
            'total_paise' => 'integer',
            'ledger_gst_paise' => 'integer',
        ];
    }

    /**
     * @return array{cgst: int, sgst: int, igst: int}
     */
    public function taxSplit(): array
    {
        if ($this->is_inter_state) {
            return ['cgst' => 0, 'sgst' => 0, 'igst' => $this->gst_paise];
        }
        $cgst = intdiv($this->gst_paise, 2);

        return ['cgst' => $cgst, 'sgst' => $this->gst_paise - $cgst, 'igst' => 0];
    }
}
