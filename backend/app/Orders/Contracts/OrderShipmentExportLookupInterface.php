<?php

namespace App\Orders\Contracts;

use App\Shared\DTOs\ShipmentRefDto;

/**
 * The outgoing shipment of each seller order, for Orders' exports. Implemented by Shipping; one call per chunk.
 */
interface OrderShipmentExportLookupInterface
{
    /**
     * The first forward shipment of each seller order (its original dispatch).
     *
     * @param  array<int, string>  $sellerOrderIds
     * @return array<string, ShipmentRefDto> keyed by seller order id; orders not shipped yet are left out
     */
    public function forwardShipmentsForSellerOrders(array $sellerOrderIds): array;
}
