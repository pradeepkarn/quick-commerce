<?php

namespace App\Orders\Exports;

use App\Exports\Contracts\ExportReport;
use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;
use App\Exports\Support\Cell;
use App\Orders\Contracts\LedgerTaxDeductionLookupInterface;
use App\Orders\Exports\Support\GstLines;

/**
 * GST TCS (section 52) per month: net taxable supplies (invoices less credit notes), the TCS due on them at 0.25%
 * CGST + 0.25% SGST within a state or 0.5% IGST between states, and what the ledger actually deducted, so the
 * seller can match it to GSTR-8 credits on the GST portal. Income-tax TDS (194-O) is shown beside it, apart from GST.
 *
 * The ledger deducts when an order's fees are worked out and reverses on cancellation or return, which can fall in
 * a different month from the invoice or credit note, hence the difference column.
 */
class TcsReport implements ExportReport
{
    public function __construct(
        private GstLines $lines,
        private LedgerTaxDeductionLookupInterface $ledger,
    ) {}

    public function label(): string
    {
        return 'TCS';
    }

    public function description(): string
    {
        return 'GST TCS by month on your net sales, against the TCS and income-tax TDS actually deducted from your payouts.';
    }

    public function options(): array
    {
        return [];
    }

    public function headings(): array
    {
        return [
            'Month', 'Taxable supplies', 'Returns (credit notes)', 'Net taxable supplies', 'Intra-state net', 'Inter-state net',
            'CGST TCS', 'SGST TCS', 'IGST TCS', 'TCS due', 'TCS deducted in ledger', 'Difference', '194-O TDS deducted',
            'Operator GSTIN',
        ];
    }

    public function rows(ExportScope $scope, ExportFilters $filters): iterable
    {
        $months = [];
        $blank = ['supplies' => 0, 'returns' => 0, 'intra' => 0, 'inter' => 0];

        foreach ($this->lines->between($scope, $filters) as $line) {
            $months[$line->month] ??= $blank;
            $months[$line->month][$line->isCreditNote ? 'returns' : 'supplies'] += $line->taxable;
            $months[$line->month][$line->interState ? 'inter' : 'intra'] += $line->sign() * $line->taxable;
        }

        $deducted = $this->ledger->monthly($scope->sellerProfileId, $filters->startUtc(), $filters->endUtc());
        foreach (array_keys($deducted) as $month) {
            $months[$month] ??= $blank;
        }

        ksort($months);
        $halfRate = (float) config('exports.tcs_rate_percent', 0.5) / 2 / 100;
        $operatorGstin = (string) config('exports.operator_gstin') ?: null;

        foreach ($months as $month => $row) {
            // TCS is never negative for a month; returns larger than sales leave nothing due
            $cgst = (int) round(max(0, $row['intra']) * $halfRate);
            $igst = (int) round(max(0, $row['inter']) * $halfRate * 2);
            $due = $cgst * 2 + $igst;
            $ledger = $deducted[$month] ?? ['tcs' => 0, 'tds' => 0];

            yield [
                $month,
                Cell::money($row['supplies']),
                Cell::money($row['returns']),
                Cell::money($row['supplies'] - $row['returns']),
                Cell::money($row['intra']),
                Cell::money($row['inter']),
                Cell::money($cgst),
                Cell::money($cgst),
                Cell::money($igst),
                Cell::money($due),
                Cell::money($ledger['tcs']),
                Cell::money($ledger['tcs'] - $due),
                Cell::money($ledger['tds']),
                $operatorGstin,
            ];
        }
    }
}
