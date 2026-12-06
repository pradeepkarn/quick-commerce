<?php

namespace App\Http\Resources\Api\V1;

use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use App\Models\User;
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
        $store = $this->store_snapshot ?? [];
        // Before a rider takes the job they see the pickup and a rough drop area; the customer's details come with it
        $user = $request->user();
        $mine = $user instanceof User && $this->relationLoaded('delivery') && $this->delivery !== null
            && $this->delivery->rider_id !== null && $this->delivery->rider_id === $user->riderProfile?->id;

        return [
            'id' => (string) $this->id,
            'orderNumber' => (string) $this->order_number,
            'status' => (string) $this->status,
            'paymentMethod' => (string) $this->payment_method,
            'paymentStatus' => (string) $this->payment_status,
            'grandTotal' => (int) $this->grand_total,
            'itemCount' => (int) $this->item_count,
            'customerName' => $mine ? (string) ($addr['receiverName'] ?? 'Customer') : 'Customer',
            'customerPhone' => $mine ? (string) ($addr['receiverPhone'] ?? '') : '',
            'addressLine' => trim(implode(', ', array_filter([
                $mine ? ($addr['houseDetails'] ?? '') : '',
                $addr['area'] ?? '',
                $addr['city'] ?? '',
            ]))),
            'pickup' => [
                'name' => (string) ($store['name'] ?? ''),
                'addressLine' => implode(', ', array_values(array_filter([
                    $store['address']['address_line1'] ?? null,
                    $store['address']['address_line2'] ?? null,
                    $store['address']['city'] ?? null,
                    $store['address']['postal_code'] ?? null,
                ], fn ($v) => is_string($v) && trim($v) !== ''))),
                'location' => isset($store['location']['lat'], $store['location']['lng'])
                    ? ['lat' => (float) $store['location']['lat'], 'lng' => (float) $store['location']['lng']]
                    : null,
            ],
            'destination' => [
                'lat' => (float) ($loc['lat'] ?? 28.5706),
                'lng' => (float) ($loc['lng'] ?? 77.3261),
            ],
            'deliveryInstructions' => $mine ? $this->delivery_instructions : null,
            'items' => $this->items->map(fn (CustomerOrderItem $i) => [
                'name' => (string) ($i->product_snapshot['name'] ?? 'Item'),
                'variantLabel' => (string) ($i->variant_snapshot['label'] ?? ''),
                'qty' => (int) $i->qty,
            ])->values()->all(),
            'placedAt' => $this->created_at?->toIso8601String() ?? now()->toIso8601String(),
        ];
    }
}
