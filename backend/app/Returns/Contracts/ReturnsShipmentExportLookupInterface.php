<?php

namespace App\Returns\Contracts;

use App\Shared\DTOs\ShipmentRefDto;

/**
 * Courier and AWB by shipment id, for Returns' exports. Implemented by Shipping; one call per chunk.
 */
interface ReturnsShipmentExportLookupInterface
{
    /**
     * @param  array<int, string>  $shipmentIds
     * @return array<string, ShipmentRefDto> keyed by shipment id
     */
    public function forShipments(array $shipmentIds): array;
}
