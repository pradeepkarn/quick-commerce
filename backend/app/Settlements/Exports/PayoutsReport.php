<?php

namespace App\Settlements\Exports;

use App\Exports\Contracts\ExportReport;
use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;
use App\Exports\Support\Cell;
use App\Settlements\Models\SellerPayout;

/**
 * One row per bank payout created in the range.
 */
class PayoutsReport implements ExportReport
{
    public function label(): string
    {
        return 'Payouts';
    }

    public function description(): string
    {
        return 'One row per bank payout: amount, deductions carried from earlier payouts, bank account, UTR and status.';
    }

    public function options(): array
    {
        return [];
    }

    public function headings(): array
    {
        return [
            'Payout created', 'Batch number', 'Cutoff date', 'Gross settlement', 'Carried balance deduction', 'Net amount',
            'Status', 'Account holder', 'Bank account', 'IFSC', 'UTR', 'Paid on', 'Failure reason',
        ];
    }

    public function rows(ExportScope $scope, ExportFilters $filters): iterable
    {
        $payouts = $scope->apply(SellerPayout::query())
            ->with('batch')
            ->whereBetween('created_at', [$filters->startUtc(), $filters->endUtc()])
            ->lazyById((int) config('exports.chunk_size', 500));

        foreach ($payouts as $payout) {
            /** @var SellerPayout $payout */
            yield [
                Cell::dateTime($payout->created_at),
                $payout->batch?->batch_number,
                Cell::date($payout->batch?->cutoff_date, convert: false),
                Cell::money($payout->gross_settlement_amount),
                Cell::money($payout->carried_balance_deduction),
                Cell::money($payout->net_amount),
                Cell::label($payout->status),
                $payout->bank_account_holder,
                $payout->bank_account_number_masked,
                $payout->bank_ifsc,
                $payout->utr,
                Cell::dateTime($payout->paid_at),
                $payout->failure_reason,
            ];
        }
    }
}
