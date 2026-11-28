<?php

namespace App\Settlements\Contracts;

use App\Settlements\DTOs\SellerOrderReferenceDto;

/**
 * Order details for Settlements' exports, implemented by Orders. Batched: one call per chunk of rows.
 */
interface SellerOrderReferenceLookupInterface
{
    /**
     * @param  array<int, string>  $sellerOrderIds
     * @return array<string, SellerOrderReferenceDto> keyed by seller order id; unknown ids are left out
     */
    public function forSellerOrders(array $sellerOrderIds): array;

    /**
     * @param  array<int, int>  $orderItemIds
     * @return array<int, string> SKU keyed by order item id
     */
    public function skusForOrderItems(array $orderItemIds): array;
}
