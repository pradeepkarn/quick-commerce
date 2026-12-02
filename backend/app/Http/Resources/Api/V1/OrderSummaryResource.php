<?php

namespace App\Http\Resources\Api\V1;

use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use App\Orders\Services\OrderStateMachine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CustomerOrder */
class OrderSummaryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $thumbnails = $this->items
            ->take(4)
            ->map(fn (CustomerOrderItem $item) => $item->product_snapshot['image'] ?? [
                'url' => asset('catalog-placeholder.png'),
                'thumbUrl' => asset('catalog-placeholder.png'),
                'alt' => 'Item',
            ])
            ->values()
            ->all();

        return [
            'id' => (string) $this->id,
            'number' => $this->order_number,
            'status' => $this->status,
            'statusLabel' => OrderStateMachine::label((string) $this->status),
            'placedAt' => $this->created_at?->toIso8601String() ?? now()->toIso8601String(),
            'deliveredAt' => $this->delivered_at?->toIso8601String(),
            'grandTotal' => (int) $this->grand_total,
            'itemCount' => (int) $this->item_count,
            'thumbnails' => $thumbnails,
            'canReorder' => $this->items->isNotEmpty(),
        ];
    }
}
