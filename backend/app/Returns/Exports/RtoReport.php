<?php

namespace App\Returns\Exports;

use App\Exports\Contracts\ExportReport;
use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;
use App\Exports\Support\Cell;
use App\Returns\Contracts\ReturnsOrderExportLookupInterface;
use App\Returns\Contracts\ReturnsShipmentExportLookupInterface;
use App\Returns\Exports\Concerns\ScopesBySellerOrder;
use App\Returns\Models\CourierClaim;
use App\Returns\Models\RtoIntakeReport;
use App\Returns\Models\UndeliveredItem;
use App\Shared\DTOs\ShipmentRefDto;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

/**
 * Shipments that came back to the seller (RTO) and items the courier failed to deliver, in the range, with any
 * courier claim raised for the shipment.
 */
class RtoReport implements ExportReport
{
    use ScopesBySellerOrder;

    public function __construct(
        private ReturnsOrderExportLookupInterface $orderLookup,
        private ReturnsShipmentExportLookupInterface $shipments,
    ) {}

    protected function orders(): ReturnsOrderExportLookupInterface
    {
        return $this->orderLookup;
    }

    public function label(): string
    {
        return 'RTO and undelivered';
    }

    public function description(): string
    {
        return 'Shipments returned to you and items not delivered: your condition report, the decision, and any courier claim.';
    }

    public function options(): array
    {
        return [];
    }

    public function headings(): array
    {
        return [
            'Type', 'Date', 'Order number', 'Seller order ID', 'Courier', 'AWB', 'SKU', 'Product', 'Units',
            'Your condition report', 'Status', 'Resolution', 'Claim number', 'Claim status', 'Claim amount', 'Borne by',
        ];
    }

    public function rows(ExportScope $scope, ExportFilters $filters): iterable
    {
        $chunkSize = (int) config('exports.chunk_size', 500);
        $range = [$filters->startUtc(), $filters->endUtc()];

        $reports = $scope->apply(RtoIntakeReport::query())->whereBetween('reported_at', $range)->lazyById($chunkSize);

        foreach ($reports->chunk($chunkSize) as $chunk) {
            /** @var LazyCollection<int, RtoIntakeReport> $chunk */
            $chunk = $chunk->collect();
            [$numbers, $shipments, $claims] = $this->lookups($chunk->pluck('seller_order_id'), $chunk->pluck('shipment_id'));

            foreach ($chunk as $report) {
                $shipment = $shipments[$report->shipment_id] ?? null;

                yield [
                    'RTO',
                    Cell::dateTime($report->reported_at),
                    $numbers[$report->seller_order_id] ?? null,
                    $report->seller_order_id,
                    $shipment?->courier,
                    $shipment?->awb,
                    null,
                    null,
                    null,
                    Cell::label($report->condition_status),
                    Cell::label($report->admin_decision),
                    null,
                    ...$this->claimCells($claims[$report->shipment_id] ?? collect()),
                ];
            }
        }

        $undelivered = $this->limitToSeller(UndeliveredItem::query(), $scope)->whereBetween('created_at', $range)->lazyById($chunkSize);

        foreach ($undelivered->chunk($chunkSize) as $chunk) {
            /** @var LazyCollection<int, UndeliveredItem> $chunk */
            $chunk = $chunk->collect();
            [$numbers, $shipments, $claims] = $this->lookups($chunk->pluck('seller_order_id'), $chunk->pluck('shipment_id'));
            $items = $this->orderLookup->orderItems($chunk->pluck('order_item_id')->map(fn ($id) => (int) $id)->unique()->values()->all());

            foreach ($chunk as $undeliveredItem) {
                $shipment = $shipments[$undeliveredItem->shipment_id] ?? null;
                $item = $items[$undeliveredItem->order_item_id] ?? null;

                yield [
                    'Undelivered ('.strtolower((string) $this->words($undeliveredItem->origin)).')',
                    Cell::dateTime($undeliveredItem->created_at),
                    $numbers[$undeliveredItem->seller_order_id] ?? null,
                    $undeliveredItem->seller_order_id,
                    $shipment?->courier,
                    $shipment?->awb,
                    $item?->sku,
                    $item?->title,
                    $undeliveredItem->units,
                    null,
                    $this->words($undeliveredItem->status),
                    $this->words($undeliveredItem->resolution),
                    ...$this->claimCells($claims[$undeliveredItem->shipment_id] ?? collect()),
                ];
            }
        }
    }

    /**
     * Order numbers, shipments and courier claims for one chunk.
     *
     * @param  Collection<int, mixed>  $sellerOrderIds
     * @param  Collection<int, mixed>  $shipmentIds
     * @return array{0: array<string, string>, 1: array<string, ShipmentRefDto>, 2: Collection<string, Collection<int, CourierClaim>>}
     */
    private function lookups(Collection $sellerOrderIds, Collection $shipmentIds): array
    {
        $shipmentIds = $shipmentIds->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();

        /** @var Collection<string, Collection<int, CourierClaim>> $claims */
        $claims = CourierClaim::query()->whereIn('shipment_id', $shipmentIds)->orderBy('created_at')->get()->groupBy('shipment_id');

        return [
            $this->orderLookup->orderNumbers($sellerOrderIds->map(fn ($id) => (string) $id)->unique()->values()->all()),
            $this->shipments->forShipments($shipmentIds),
            $claims,
        ];
    }

    /**
     * A shipment can have more than one claim: numbers, statuses and payers are joined, amounts added up.
     *
     * @param  Collection<int, CourierClaim>  $claims
     * @return list<string|null>
     */
    private function claimCells(Collection $claims): array
    {
        if ($claims->isEmpty()) {
            return [null, null, null, null];
        }

        return [
            $claims->pluck('claim_number')->join('; '),
            $claims->map(fn (CourierClaim $claim) => Cell::label($claim->status))->join('; '),
            Cell::money((int) $claims->sum('claim_amount_paise')),
            $claims->map(fn (CourierClaim $claim) => $this->words($claim->bearer))->unique()->join('; '),
        ];
    }
}
