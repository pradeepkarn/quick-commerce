<?php

namespace App\Http\Resources\Api\V1;

use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CustomerOrder */
class RiderOrderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $addr = $this->address_snapshot ?? [];
        $loc = is_array($addr['location'] ?? null) ? $addr['location'] : ['lat' => 28.5706, 'lng' => 77.3261];

        return [
            'id' => (string) $this->id,
            'orderNumber' => (string) $this->order_number,
            'status' => (string) $this->status,
            'paymentMethod' => (string) $this->payment_method,
            'paymentStatus' => (string) $this->payment_status,
            'grandTotal' => (int) $this->grand_total,
            'itemCount' => (int) $this->item_count,
            'customerName' => (string) ($addr['receiverName'] ?? 'Customer'),
            'customerPhone' => (string) ($addr['receiverPhone'] ?? ''),
            'addressLine' => trim(implode(', ', array_filter([
                $addr['houseDetails'] ?? '',
                $addr['area'] ?? '',
                $addr['city'] ?? '',
            ]))),
            'destination' => [
                'lat' => (float) ($loc['lat'] ?? 28.5706),
                'lng' => (float) ($loc['lng'] ?? 77.3261),
            ],
            'deliveryInstructions' => $this->delivery_instructions,
            'items' => $this->items->map(fn (CustomerOrderItem $i) => [
                'name' => (string) ($i->product_snapshot['name'] ?? 'Item'),
                'variantLabel' => (string) ($i->variant_snapshot['label'] ?? ''),
                'qty' => (int) $i->qty,
            ])->values()->all(),
            'placedAt' => $this->created_at?->toIso8601String() ?? now()->toIso8601String(),
        ];
    }
}
