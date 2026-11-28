<?php

namespace App\Orders\Exports;

use App\Exports\Contracts\ExportReport;
use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;
use App\Exports\Support\Cell;
use App\Orders\Exports\Support\GstLines;
use App\Support\GstStateCodes;

/**
 * Sales to customers (B2C) by month, place of supply and GST rate, with credit notes taken off in the month they
 * were issued: the figures for GSTR-1 (B2C small). Invoices count by invoice date (the time of supply).
 */
class GstSalesReport implements ExportReport
{
    public function __construct(
        private GstLines $lines,
    ) {}

    public function label(): string
    {
        return 'GST sales';
    }

    public function description(): string
    {
        return 'Your sales by month, state and GST rate, less credit notes: taxable value, CGST, SGST and IGST for GSTR-1.';
    }

    public function options(): array
    {
        return [];
    }

    public function headings(): array
    {
        return [
            'Month', 'Place of supply', 'State code', 'Supply type', 'GST rate', 'Invoices', 'Invoice taxable value',
            'Credit notes', 'Credit note taxable value', 'Net taxable value', 'Net CGST', 'Net SGST', 'Net IGST',
            'Net total tax', 'Net value including tax',
        ];
    }

    public function rows(ExportScope $scope, ExportFilters $filters): iterable
    {
        $groups = [];

        foreach ($this->lines->between($scope, $filters) as $line) {
            $key = implode('|', [$line->month, $line->placeOfSupply, $line->interState ? '1' : '0', $line->rateLabel()]);
            $group = $groups[$key] ?? [
                'month' => $line->month, 'state' => $line->placeOfSupply, 'inter' => $line->interState, 'rate' => $line->rateLabel(),
                'invoices' => [], 'invoice_taxable' => 0, 'notes' => [], 'note_taxable' => 0,
                'taxable' => 0, 'cgst' => 0, 'sgst' => 0, 'igst' => 0,
            ];

            if ($line->isCreditNote) {
                $group['notes'][$line->documentNumber] = true;
                $group['note_taxable'] += $line->taxable;
            } else {
                $group['invoices'][$line->documentNumber] = true;
                $group['invoice_taxable'] += $line->taxable;
            }

            $split = $line->split();
            $group['taxable'] += $line->sign() * $line->taxable;
            $group['cgst'] += $line->sign() * $split['cgst'];
            $group['sgst'] += $line->sign() * $split['sgst'];
            $group['igst'] += $line->sign() * $split['igst'];
            $groups[$key] = $group;
        }

        ksort($groups);

        foreach ($groups as $group) {
            $tax = $group['cgst'] + $group['sgst'] + $group['igst'];

            yield [
                $group['month'],
                $group['state'],
                GstStateCodes::for($group['state']),
                $group['inter'] ? 'Inter-state' : 'Intra-state',
                $group['rate'],
                count($group['invoices']),
                Cell::money($group['invoice_taxable']),
                count($group['notes']),
                Cell::money($group['note_taxable']),
                Cell::money($group['taxable']),
                Cell::money($group['cgst']),
                Cell::money($group['sgst']),
                Cell::money($group['igst']),
                Cell::money($tax),
                Cell::money($group['taxable'] + $tax),
            ];
        }
    }
}
