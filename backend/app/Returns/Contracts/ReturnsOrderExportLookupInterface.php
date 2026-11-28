<?php

namespace App\Returns\Contracts;

use App\Returns\DTOs\ExportOrderItemDto;
use App\Returns\DTOs\ExportRefundDto;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Order details for Returns' exports, implemented by Orders. Batched: one call per chunk of rows.
 */
interface ReturnsOrderExportLookupInterface
{
    /**
     * A query selecting the ids of one seller's seller orders, for whereIn() on tables that carry only a seller
     * order id (return requests, undelivered items).
     */
    public function sellerOrderIdsQuery(int $sellerProfileId): Builder;

    /**
     * @param  array<int, string>  $sellerOrderIds
     * @return array<string, string> order number keyed by seller order id
     */
    public function orderNumbers(array $sellerOrderIds): array;

    /**
     * @param  array<int, int>  $orderItemIds
     * @return array<int, ExportOrderItemDto> keyed by order item id
     */
    public function orderItems(array $orderItemIds): array;

    /**
     * @param  array<int, string>  $refundIds
     * @return array<string, ExportRefundDto> keyed by refund id
     */
    public function refunds(array $refundIds): array;
}
