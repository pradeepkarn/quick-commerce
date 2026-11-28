<?php

namespace App\Orders\Exports;

use App\Exports\Contracts\ExportReport;
use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;
use App\Exports\Support\Cell;
use App\Orders\Exports\Support\GstLines;

/**
 * The HSN-wise summary of GSTR-1 (table 12): per month, HSN and GST rate, the net quantity and values after credit
 * notes. Every product is sold by the piece, so the unit (UQC) is NOS.
 */
class GstHsnReport implements ExportReport
{
    public function __construct(
        private GstLines $lines,
    ) {}

    public function label(): string
    {
        return 'HSN summary';
    }

    public function description(): string
    {
        return 'Your sales by month and HSN code, less credit notes: quantity, taxable value and tax for GSTR-1 table 12.';
    }

    public function options(): array
    {
        return [];
    }

    public function headings(): array
    {
        return [
            'Month', 'HSN', 'Description', 'UQC', 'GST rate', 'Net quantity', 'Net taxable value', 'Net IGST', 'Net CGST',
            'Net SGST', 'Net total value',
        ];
    }

    public function rows(ExportScope $scope, ExportFilters $filters): iterable
    {
        $groups = [];

        foreach ($this->lines->between($scope, $filters) as $line) {
            $hsn = $line->hsn ?: 'Not set';
            $key = implode('|', [$line->month, $hsn, $line->rateLabel()]);
            $group = $groups[$key] ?? [
                'month' => $line->month, 'hsn' => $hsn, 'rate' => $line->rateLabel(), 'description' => $line->title,
                'units' => 0, 'taxable' => 0, 'cgst' => 0, 'sgst' => 0, 'igst' => 0,
            ];

            $split = $line->split();
            $group['units'] += $line->sign() * $line->units;
            $group['taxable'] += $line->sign() * $line->taxable;
            $group['cgst'] += $line->sign() * $split['cgst'];
            $group['sgst'] += $line->sign() * $split['sgst'];
            $group['igst'] += $line->sign() * $split['igst'];
            $groups[$key] = $group;
        }

        ksort($groups);

        foreach ($groups as $group) {
            yield [
                $group['month'],
                $group['hsn'],
                $group['description'],
                'NOS',
                $group['rate'],
                $group['units'],
                Cell::money($group['taxable']),
                Cell::money($group['igst']),
                Cell::money($group['cgst']),
                Cell::money($group['sgst']),
                Cell::money($group['taxable'] + $group['cgst'] + $group['sgst'] + $group['igst']),
            ];
        }
    }
}
