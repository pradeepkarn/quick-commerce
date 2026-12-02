<?php

namespace App\Http\Resources\Api\V1;

use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use App\Orders\Services\OrderStateMachine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CustomerOrder */
class SellerOrderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $nextStatus = OrderStateMachine::nextForActor((string) $this->status, OrderStateMachine::ACTOR_SELLER);
        if ($this->status === 'placed' && $this->payment_method !== 'cod') {
            $nextStatus = null;
        }

        $addr = $this->address_snapshot ?? [];

        return [
            'id' => (string) $this->id,
            'orderNumber' => (string) $this->order_number,
            'status' => (string) $this->status,
            'statusLabel' => OrderStateMachine::label((string) $this->status),
            'nextStatus' => $nextStatus,
            'nextStatusLabel' => $nextStatus ? OrderStateMachine::label($nextStatus) : null,
            'paymentMethod' => (string) $this->payment_method,
            'paymentStatus' => (string) $this->payment_status,
            'grandTotal' => (int) $this->grand_total,
            'itemCount' => (int) $this->item_count,
            'customerName' => (string) ($addr['receiverName'] ?? $this->user->name ?? 'Customer'),
            'customerPhone' => (string) ($addr['receiverPhone'] ?? $this->user->phone ?? ''),
            'addressLine' => trim(implode(', ', array_filter([
                $addr['houseDetails'] ?? '',
                $addr['area'] ?? '',
                $addr['city'] ?? '',
            ]))),
            'items' => $this->items->map(fn (CustomerOrderItem $item) => [
                'name' => (string) ($item->product_snapshot['name'] ?? 'Item'),
                'variantLabel' => (string) ($item->variant_snapshot['label'] ?? ''),
                'qty' => (int) $item->qty,
                'lineTotal' => (int) $item->line_total,
            ])->values()->all(),
            'placedAt' => $this->created_at?->toIso8601String() ?? now()->toIso8601String(),
        ];
    }
}
