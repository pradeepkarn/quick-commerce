<?php

namespace App\Settlements\Services;

use App\Sellers\Contracts\SellerTaxDetailsLookupInterface;
use App\Settlements\Enums\LedgerEntryType;
use App\Settlements\Models\FeeInvoiceSequence;
use App\Settlements\Models\SellerFeeInvoice;
use App\Settlements\Models\SellerLedgerEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Khilauna's monthly GST tax invoice to each seller for its fees (docs/prompts/fee-invoices.md).
 *
 * The month's fees come from the seller's ledger, exactly as they were taken from payouts: commission, closing fee,
 * payment collection fee and shipping fee, less any of them reversed in the same month (cancellations, returns to
 * origin, returns). GST on the invoice is the configured rate on each line's taxable value; the GST actually deducted
 * is kept beside it for reconciling. One invoice per seller per month, numbered in Khilauna's own series per financial
 * year (KF/2627/00001). A month where reversals outweigh the fees gets no invoice and is reported.
 */
class FeeInvoiceService
{
    public const LABELS = [
        'commission' => 'Marketplace commission',
        'closing' => 'Fixed closing fee',
        'collection' => 'Payment collection fee',
        'shipping' => 'Shipping fee',
    ];

    public const ISSUED = 'issued';

    public const WOULD_ISSUE = 'would_issue';

    public const EXISTS = 'exists';

    public const NET_CREDIT = 'net_credit';

    public const NO_SELLER = 'no_seller';

    public function __construct(private readonly SellerTaxDetailsLookupInterface $sellers) {}

    /**
     * @param  CarbonImmutable  $month  any day in the month
     * @return list<array{seller_profile_id: int, status: string, taxable: int, gst: int, invoice_number: string|null}>
     */
    public function issueForMonth(CarbonImmutable $month, bool $apply): array
    {
        $tz = (string) config('settlements.timezone', 'Asia/Kolkata');
        $local = CarbonImmutable::create($month->year, $month->month, 1, 0, 0, 0, $tz);
        $from = $local->setTimezone(config('app.timezone'));
        $to = $local->addMonth()->setTimezone(config('app.timezone'));
        $period = $local->format('Y-m');
        $invoiceDate = $local->endOfMonth()->startOfDay();

        $entries = SellerLedgerEntry::query()
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->whereIn('type', [
                LedgerEntryType::Commission->value, LedgerEntryType::ClosingFee->value, LedgerEntryType::CollectionFee->value,
                LedgerEntryType::ShippingFee->value, LedgerEntryType::GstOnFees->value, LedgerEntryType::Reversal->value,
            ])
            ->orderBy('id')
            ->get()
            ->groupBy('seller_profile_id');

        $results = [];
        foreach ($entries as $sellerId => $sellerEntries) {
            $amounts = ['commission' => 0, 'closing' => 0, 'collection' => 0, 'shipping' => 0, 'gst' => 0];
            foreach ($sellerEntries as $entry) {
                // Fees are debits (negative); their reversals credit them back
                match (self::kindOf($entry)) {
                    'commission' => $amounts['commission'] -= (int) $entry->amount,
                    'closing' => $amounts['closing'] -= (int) $entry->amount,
                    'collection' => $amounts['collection'] -= (int) $entry->amount,
                    'shipping' => $amounts['shipping'] -= (int) $entry->amount,
                    'gst' => $amounts['gst'] -= (int) $entry->amount,
                    default => null,
                };
            }
            $result = $this->issueOne((int) $sellerId, $period, $invoiceDate, $amounts, $apply);
            if ($result !== null) {
                $results[] = $result;
            }
        }

        return $results;
    }

    /**
     * @param  array{commission: int, closing: int, collection: int, shipping: int, gst: int}  $amounts
     * @return array{seller_profile_id: int, status: string, taxable: int, gst: int, invoice_number: string|null}|null
     */
    private function issueOne(int $sellerId, string $period, CarbonImmutable $invoiceDate, array $amounts, bool $apply): ?array
    {
        $rate = (float) config('settlements.fee_invoice.gst_rate', 18);
        $sac = (array) config('settlements.fee_invoice.sac', []);

        $lines = [];
        foreach (self::LABELS as $key => $label) {
            if ($amounts[$key] !== 0) {
                $lines[] = [
                    'key' => $key,
                    'label' => $label,
                    'sac' => (string) ($sac[$key] ?? '998599'),
                    'taxable' => $amounts[$key],
                    'gst' => (int) round($amounts[$key] * $rate / 100, 0, PHP_ROUND_HALF_UP),
                ];
            }
        }
        $taxable = array_sum(array_column($lines, 'taxable'));
        $gst = array_sum(array_column($lines, 'gst'));
        if ($lines === []) {
            return null;
        }

        $row = ['seller_profile_id' => $sellerId, 'taxable' => $taxable, 'gst' => $gst, 'invoice_number' => null];
        $existing = SellerFeeInvoice::where('seller_profile_id', $sellerId)->where('period', $period)->first();
        if ($existing !== null) {
            return ['status' => self::EXISTS, 'invoice_number' => $existing->invoice_number] + $row;
        }
        if ($taxable <= 0) {
            return ['status' => self::NET_CREDIT] + $row;
        }
        $recipient = $this->sellers->getSellerTaxDetails($sellerId);
        if ($recipient === null) {
            return ['status' => self::NO_SELLER] + $row;
        }
        if (! $apply) {
            return ['status' => self::WOULD_ISSUE] + $row;
        }

        $supplier = (array) config('settlements.fee_invoice.supplier');
        $interState = mb_strtolower(trim($recipient->state)) !== mb_strtolower(trim((string) ($supplier['state'] ?? '')));

        $invoice = DB::transaction(function () use ($sellerId, $period, $invoiceDate, $supplier, $recipient, $interState, $lines, $taxable, $gst, $amounts) {
            $fy = self::financialYear($invoiceDate);

            return SellerFeeInvoice::create([
                'invoice_number' => $this->nextNumber($fy),
                'financial_year' => $fy,
                'period' => $period,
                'invoice_date' => $invoiceDate->toDateString(),
                'seller_profile_id' => $sellerId,
                'supplier' => [
                    'legal_name' => (string) ($supplier['legal_name'] ?? ''),
                    'gstin' => (string) ($supplier['gstin'] ?? ''),
                    'address' => (string) ($supplier['address'] ?? ''),
                    'state' => (string) ($supplier['state'] ?? ''),
                ],
                'recipient' => [
                    'legal_name' => $recipient->legalName,
                    'gstin' => $recipient->gstin,
                    'address' => $recipient->address,
                    'state' => $recipient->state,
                ],
                'place_of_supply' => $recipient->state,
                'is_inter_state' => $interState,
                'lines' => $lines,
                'taxable_paise' => $taxable,
                'gst_paise' => $gst,
                'total_paise' => $taxable + $gst,
                'ledger_gst_paise' => $amounts['gst'],
            ]);
        });

        return ['status' => self::ISSUED, 'invoice_number' => $invoice->invoice_number] + $row;
    }

    /** An invoice by id, only when it belongs to the given seller (when one is given) */
    public function find(int $id, ?int $sellerProfileId = null): ?SellerFeeInvoice
    {
        return SellerFeeInvoice::query()
            ->whereKey($id)
            ->when($sellerProfileId !== null, fn ($q) => $q->where('seller_profile_id', $sellerProfileId))
            ->first();
    }

    /** Which fee a ledger entry is (null: not a fee, e.g. a sale, TCS or TDS) */
    public static function kindOf(SellerLedgerEntry $entry): ?string
    {
        $type = $entry->type;
        if ($type !== LedgerEntryType::Reversal) {
            return match ($type) {
                LedgerEntryType::Commission => 'commission',
                LedgerEntryType::ClosingFee => 'closing',
                LedgerEntryType::CollectionFee => 'collection',
                LedgerEntryType::ShippingFee => 'shipping',
                LedgerEntryType::GstOnFees => 'gst',
                default => null,
            };
        }

        // A reversal keeps the reversed entry's key, e.g. "reversal:settlement:{order}:commission:{item}"
        $key = (string) $entry->source_key;

        return match (true) {
            str_contains($key, ':gst_on_fees') => 'gst',
            str_contains($key, ':commission') => 'commission',
            str_contains($key, ':closing_fee') => 'closing',
            str_contains($key, ':collection_fee') => 'collection',
            str_contains($key, 'shipping') => 'shipping',
            default => null,
        };
    }

    /** "2627" for April 2026 to March 2027 */
    public static function financialYear(CarbonImmutable $date): string
    {
        $start = $date->month >= 4 ? $date->year : $date->year - 1;

        return sprintf('%02d%02d', $start % 100, ($start + 1) % 100);
    }

    private function nextNumber(string $financialYear): string
    {
        $sequence = FeeInvoiceSequence::where('financial_year', $financialYear)->lockForUpdate()->first();
        if ($sequence === null) {
            FeeInvoiceSequence::create(['financial_year' => $financialYear, 'last_sequence' => 0]);
            $sequence = FeeInvoiceSequence::where('financial_year', $financialYear)->lockForUpdate()->firstOrFail();
        }
        $next = $sequence->last_sequence + 1;
        $sequence->update(['last_sequence' => $next]);

        // GST document numbers: at most 16 characters
        return sprintf('%s/%s/%05d', (string) config('settlements.fee_invoice.prefix', 'KF'), $financialYear, $next);
    }
}
