<?php

namespace App\Http\Resources\Api\V1;

use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use App\Models\CustomerOrderTransaction;
use App\Orders\Services\AppOrderCancellation;
use App\Orders\Services\AppOrderCharges;
use App\Payments\Services\AppOrderPaymentService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CustomerOrder */
class OrderDetailResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $items = $this->items->map(fn (CustomerOrderItem $item) => [
            'product' => $item->product_snapshot,
            'variant' => $item->variant_snapshot,
            'qty' => (int) $item->qty,
            'lineTotal' => (int) $item->line_total,
            'lineMrp' => (int) $item->line_mrp,
        ])->values()->all();

        $canCancel = in_array($this->status, AppOrderCancellation::CANCELLABLE, true);
        $canRate = $this->status === 'delivered' && $this->delivery_rating === null;

        return [
            ...(new OrderSummaryResource($this->resource))->resolve($request),
            'items' => $items,
            'bill' => $this->bill_snapshot,
            'platformFees' => app(AppOrderCharges::class)->platformFees($this->resource),
            'address' => $this->address_snapshot,
            'paymentMethod' => $this->payment_method,
            'paymentStatus' => $this->payment_status,
            'deliveryOtp' => $this->delivery_otp,
            'deliveryInstructions' => $this->delivery_instructions,
            'timeline' => $this->timeline ?? [],
            'canCancel' => $canCancel,
            'canRate' => $canRate,
            'invoiceUrl' => null,
            'refund' => $this->serializeRefund(),
        ];
    }

    /** @return array{amount: int, status: string, toMethod: string}|null */
    private function serializeRefund(): ?array
    {
        $refunds = CustomerOrderTransaction::query()
            ->where('customer_order_id', $this->id)
            ->where('type', AppOrderPaymentService::TYPE_REFUND)
            ->where('status', '!=', 'failed')
            ->get();

        if ($refunds->isEmpty()) {
            return null;
        }

        $manual = $refunds->contains(fn (CustomerOrderTransaction $t) => $t->gateway === AppOrderPaymentService::GATEWAY_MANUAL);

        return [
            'amount' => (int) $refunds->sum('amount'),
            'status' => $refunds->every(fn (CustomerOrderTransaction $t) => $t->status === 'processed') ? 'done' : 'processing',
            'toMethod' => $this->payment_method === 'cod' || $manual ? 'UPI / bank transfer' : strtoupper((string) $this->payment_method),
        ];
    }
}
