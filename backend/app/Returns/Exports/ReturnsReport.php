<?php

namespace App\Returns\Exports;

use App\Exports\Contracts\ExportReport;
use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;
use App\Exports\Support\Cell;
use App\Returns\Contracts\ReturnsOrderExportLookupInterface;
use App\Returns\Enums\ReturnFault;
use App\Returns\Enums\RtoConditionStatus;
use App\Returns\Exports\Concerns\ScopesBySellerOrder;
use App\Returns\Models\ReturnRequest;
use Illuminate\Support\LazyCollection;

/**
 * One row per item on customer return requests created in the range. Customer notes and photos are left out.
 */
class ReturnsReport implements ExportReport
{
    use ScopesBySellerOrder;

    public function __construct(
        private ReturnsOrderExportLookupInterface $orderLookup,
    ) {}

    protected function orders(): ReturnsOrderExportLookupInterface
    {
        return $this->orderLookup;
    }

    public function label(): string
    {
        return 'Returns';
    }

    public function description(): string
    {
        return 'One row per item customers asked to return: reason, status, your condition report, QC result and refund.';
    }

    public function options(): array
    {
        return [];
    }

    public function headings(): array
    {
        return [
            'Return ID', 'Order number', 'Seller order ID', 'Requested on', 'Reason', 'Customer wants', 'Status', 'SKU',
            'Product', 'Variant', 'Units', 'Received on', 'Your condition report', 'Your notes', 'QC result', 'QC outcome',
            'Fault', 'Refund amount (whole return)', 'Refund status', 'Refunded on', 'Replacement seller order', 'Closed reason',
        ];
    }

    public function rows(ExportScope $scope, ExportFilters $filters): iterable
    {
        $chunkSize = (int) config('exports.chunk_size', 500);

        $requests = $this->limitToSeller(ReturnRequest::query(), $scope)
            ->with('items')
            ->whereBetween('created_at', [$filters->startUtc(), $filters->endUtc()])
            ->lazyById($chunkSize);

        foreach ($requests->chunk($chunkSize) as $chunk) {
            /** @var LazyCollection<int, ReturnRequest> $chunk */
            $chunk = $chunk->collect();
            $numbers = $this->orderLookup->orderNumbers($chunk->map(fn (ReturnRequest $r) => $r->seller_order_id)->unique()->values()->all());
            $items = $this->orderLookup->orderItems($chunk->flatMap(fn (ReturnRequest $r) => $r->items->pluck('order_item_id'))->map(fn ($id) => (int) $id)->unique()->values()->all());
            $refunds = $this->orderLookup->refunds($chunk->pluck('refund_id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all());

            foreach ($chunk as $request) {
                $refund = $request->refund_id ? ($refunds[$request->refund_id] ?? null) : null;

                foreach ($request->items as $line) {
                    $item = $items[$line->order_item_id] ?? null;

                    yield [
                        $request->id,
                        $numbers[$request->seller_order_id] ?? null,
                        $request->seller_order_id,
                        Cell::dateTime($request->created_at),
                        Cell::label($request->reason),
                        $this->words($request->preference),
                        Cell::label($request->status),
                        $item?->sku,
                        $item?->title,
                        $item?->variantTitle,
                        $line->units,
                        Cell::dateTime($request->received_at),
                        $request->seller_condition ? (RtoConditionStatus::tryFrom($request->seller_condition)?->label() ?? $this->words($request->seller_condition)) : null,
                        $request->seller_report_notes,
                        $this->words($request->qc_result),
                        $this->words($request->qc_outcome),
                        $request->qc_fault ? (ReturnFault::tryFrom($request->qc_fault)?->label() ?? $this->words($request->qc_fault)) : null,
                        Cell::money($refund?->amountPaise),
                        $refund?->status,
                        Cell::dateTime($refund?->paidAt),
                        $request->replacement_seller_order_id,
                        $request->closed_reason,
                    ];
                }
            }
        }
    }
}
