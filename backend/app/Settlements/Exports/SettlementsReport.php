<?php

namespace App\Settlements\Exports;

use App\Exports\Contracts\ExportReport;
use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;
use App\Exports\Support\Cell;
use App\Settlements\Contracts\SellerOrderReferenceLookupInterface;
use App\Settlements\Enums\LedgerEntryType;
use App\Settlements\Enums\SettlementStatus;
use App\Settlements\Models\SellerLedgerEntry;
use App\Settlements\Models\SellerOrderSettlement;
use Illuminate\Support\LazyCollection;

/**
 * One row per settlement created in the range, the same rule as the monthly statement page so the totals agree.
 * Fee columns are the order's ledger debits by type, so they match what was actually taken.
 */
class SettlementsReport implements ExportReport
{
    private const FEE_TYPES = [
        LedgerEntryType::Commission,
        LedgerEntryType::ClosingFee,
        LedgerEntryType::ShippingFee,
        LedgerEntryType::CollectionFee,
        LedgerEntryType::GstOnFees,
        LedgerEntryType::Tcs,
        LedgerEntryType::Tds,
    ];

    public function __construct(
        private SellerOrderReferenceLookupInterface $orders,
    ) {}

    public function label(): string
    {
        return 'Settlements';
    }

    public function description(): string
    {
        return 'One row per order settlement: sale amount, every fee and tax taken, net payout, and when it was paid.';
    }

    public function options(): array
    {
        return ['include_void' => 'Include cancelled (void) settlements'];
    }

    public function headings(): array
    {
        return [
            'Order number', 'Seller order ID', 'Type', 'Invoice number', 'Order date', 'Delivered on', 'Settlement created',
            'Gross amount', 'Commission', 'Closing fee', 'Shipping fee', 'Collection fee', 'GST on fees', 'TCS', 'TDS',
            'Total deductions', 'Net payout', 'Claimable credits', 'Status', 'Hold until', 'Payout batch', 'UTR', 'Paid on',
        ];
    }

    public function rows(ExportScope $scope, ExportFilters $filters): iterable
    {
        $query = $scope->apply(SellerOrderSettlement::query())
            ->with('payout.batch')
            ->whereBetween('created_at', [$filters->startUtc(), $filters->endUtc()])
            ->when(! $filters->option('include_void'), fn ($q) => $q->where('status', '!=', SettlementStatus::Void->value));

        foreach ($query->lazyById((int) config('exports.chunk_size', 500))->chunk((int) config('exports.chunk_size', 500)) as $chunk) {
            /** @var LazyCollection<int, SellerOrderSettlement> $chunk */
            $chunk = $chunk->collect();
            $ids = $chunk->pluck('seller_order_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
            $refs = $this->orders->forSellerOrders($ids);
            $fees = $this->feesBySellerOrder($ids);

            foreach ($chunk as $settlement) {
                $ref = $refs[$settlement->seller_order_id] ?? null;
                // Fee debits belong to the order itself; reship and return settlements carry their own totals only
                $fee = fn (LedgerEntryType $type): ?string => $settlement->kind === SellerOrderSettlement::KIND_ORDER
                    ? Cell::money($fees[$settlement->seller_order_id][$type->value] ?? 0)
                    : null;

                yield [
                    $ref?->orderNumber,
                    $settlement->seller_order_id,
                    ucfirst($settlement->kind),
                    $ref?->invoiceNumber,
                    Cell::dateTime($ref?->placedAt),
                    Cell::dateTime($ref?->deliveredAt),
                    Cell::dateTime($settlement->created_at),
                    Cell::money($settlement->gross_amount),
                    $fee(LedgerEntryType::Commission),
                    $fee(LedgerEntryType::ClosingFee),
                    $fee(LedgerEntryType::ShippingFee),
                    $fee(LedgerEntryType::CollectionFee),
                    $fee(LedgerEntryType::GstOnFees),
                    $fee(LedgerEntryType::Tcs),
                    $fee(LedgerEntryType::Tds),
                    Cell::money($settlement->total_deductions),
                    Cell::money($settlement->net_payout),
                    Cell::money($settlement->claimable_credits),
                    Cell::label($settlement->status),
                    Cell::dateTime($settlement->hold_until),
                    $settlement->payout?->batch?->batch_number,
                    $settlement->payout?->utr,
                    Cell::dateTime($settlement->paid_at),
                ];
            }
        }
    }

    /**
     * Fee debits per seller order and type, as positive paise. Reversals are left out, as on the statement page.
     *
     * @param  array<int, string>  $sellerOrderIds
     * @return array<string, array<string, int>>
     */
    private function feesBySellerOrder(array $sellerOrderIds): array
    {
        $fees = [];

        SellerLedgerEntry::query()
            ->whereIn('seller_order_id', $sellerOrderIds)
            ->whereIn('type', array_map(fn (LedgerEntryType $type) => $type->value, self::FEE_TYPES))
            ->selectRaw('seller_order_id, type, SUM(amount) AS total')
            ->groupBy('seller_order_id', 'type')
            ->toBase()
            ->get()
            ->each(function (object $row) use (&$fees) {
                $fees[(string) $row->seller_order_id][(string) $row->type] = abs((int) $row->total);
            });

        return $fees;
    }
}
