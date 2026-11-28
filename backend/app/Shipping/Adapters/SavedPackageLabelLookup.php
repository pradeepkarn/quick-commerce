<?php

namespace App\Shipping\Adapters;

use App\Orders\Contracts\PackageLabelLookupInterface;
use App\Shipping\Models\Shipment;
use Illuminate\Support\Facades\Storage;

/** Labels saved at booking (shipping_labels/…); never asks the courier for one. */
class SavedPackageLabelLookup implements PackageLabelLookupInterface
{
    public function hasSavedLabel(string $sellerOrderId): bool
    {
        return $this->shipment($sellerOrderId) !== null;
    }

    public function savedLabel(string $sellerOrderId): ?string
    {
        $shipment = $this->shipment($sellerOrderId);

        return $shipment !== null ? (string) Storage::disk('local')->get((string) $shipment->label_path) : null;
    }

    private function shipment(string $sellerOrderId): ?Shipment
    {
        $shipment = Shipment::where('seller_order_id', $sellerOrderId)->whereNotNull('label_path')->latest('created_at')->first();

        return $shipment !== null && Storage::disk('local')->exists((string) $shipment->label_path) ? $shipment : null;
    }
}
