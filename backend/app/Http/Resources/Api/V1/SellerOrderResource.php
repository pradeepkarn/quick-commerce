<?php

namespace App\Http\Resources\Api\V1;

use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use App\Orders\Services\OrderStateMachine;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Tenancy\MerchantContext;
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
        // Pickers pick and pack: the customer's phone and address are for whoever hands the order over
        $picker = MerchantContext::access($request)?->role === StoreStaffRole::Picker;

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
            'customerPhone' => $picker ? '' : (string) ($addr['receiverPhone'] ?? $this->user->phone ?? ''),
            'addressLine' => $picker ? '' : trim(implode(', ', array_filter([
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
