<?php

namespace App\Shipping\Adapters;

use App\Orders\Contracts\OrderShipmentExportLookupInterface;
use App\Returns\Contracts\ReturnsShipmentExportLookupInterface;
use App\Shared\DTOs\ShipmentRefDto;
use App\Shipping\Enums\ShipmentDirection;
use App\Shipping\Models\Shipment;
use App\Shipping\Support\CarrierLabel;

/**
 * Courier and AWB for Orders' and Returns' exports.
 */
class ShipmentExportLookupAdapter implements OrderShipmentExportLookupInterface, ReturnsShipmentExportLookupInterface
{
    public function forwardShipmentsForSellerOrders(array $sellerOrderIds): array
    {
        if ($sellerOrderIds === []) {
            return [];
        }

        $refs = [];

        Shipment::query()
            ->whereIn('seller_order_id', array_values(array_unique($sellerOrderIds)))
            ->where('direction', ShipmentDirection::Forward->value)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'seller_order_id', 'provider', 'awb', 'created_at'])
            ->each(function (Shipment $shipment) use (&$refs) {
                // The first forward shipment is the original dispatch; later ones are reships or replacements
                $refs[$shipment->seller_order_id] ??= $this->toRef($shipment);
            });

        return $refs;
    }

    public function forShipments(array $shipmentIds): array
    {
        if ($shipmentIds === []) {
            return [];
        }

        $refs = [];

        Shipment::query()
            ->whereIn('id', array_values(array_unique($shipmentIds)))
            ->get(['id', 'provider', 'awb'])
            ->each(function (Shipment $shipment) use (&$refs) {
                $refs[(string) $shipment->id] = $this->toRef($shipment);
            });

        return $refs;
    }

    private function toRef(Shipment $shipment): ShipmentRefDto
    {
        return new ShipmentRefDto((string) $shipment->id, CarrierLabel::for((string) $shipment->provider), $shipment->awb);
    }
}
