<?php

namespace App\Settlements\Exports;

use App\Exports\Contracts\ExportReport;
use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;
use App\Exports\Support\Cell;
use App\Settlements\Contracts\SellerOrderReferenceLookupInterface;
use App\Settlements\Models\SellerLedgerEntry;
use Illuminate\Support\LazyCollection;

/**
 * Every credit and debit in the range, oldest first, with a running balance that continues from before the range,
 * so back-to-back months join up.
 */
class LedgerReport implements ExportReport
{
    public function __construct(
        private SellerOrderReferenceLookupInterface $orders,
    ) {}

    public function label(): string
    {
        return 'Ledger';
    }

    public function description(): string
    {
        return 'Every credit and debit on your account, oldest first, with a running balance.';
    }

    public function options(): array
    {
        return [];
    }

    public function headings(): array
    {
        return [
            'Date', 'Type', 'Description', 'Order number', 'Seller order ID', 'SKU', 'Amount', 'Payout batch', 'Running balance',
        ];
    }

    public function rows(ExportScope $scope, ExportFilters $filters): iterable
    {
        $balance = (int) $scope->apply(SellerLedgerEntry::query())
            ->where('created_at', '<', $filters->startUtc())
            ->sum('amount');

        $chunkSize = (int) config('exports.chunk_size', 500);
        $entries = $scope->apply(SellerLedgerEntry::query())
            ->with('payout.batch')
            ->whereBetween('created_at', [$filters->startUtc(), $filters->endUtc()])
            ->lazyById($chunkSize);

        foreach ($entries->chunk($chunkSize) as $chunk) {
            /** @var LazyCollection<int, SellerLedgerEntry> $chunk */
            $chunk = $chunk->collect();
            $refs = $this->orders->forSellerOrders($chunk->pluck('seller_order_id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all());
            $skus = $this->orders->skusForOrderItems($chunk->pluck('order_item_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all());

            foreach ($chunk as $entry) {
                $balance += $entry->amount;

                yield [
                    Cell::dateTime($entry->created_at),
                    Cell::label($entry->type),
                    $entry->description,
                    $entry->seller_order_id ? ($refs[$entry->seller_order_id]->orderNumber ?? null) : null,
                    $entry->seller_order_id,
                    $entry->order_item_id ? ($skus[$entry->order_item_id] ?? null) : null,
                    Cell::money($entry->amount),
                    $entry->payout?->batch?->batch_number,
                    Cell::money($balance),
                ];
            }
        }
    }
}
