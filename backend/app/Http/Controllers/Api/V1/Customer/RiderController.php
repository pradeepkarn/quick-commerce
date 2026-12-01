<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Delivery\DeliveryDispatcher;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderDelivery;
use App\Models\Rider;
use App\Models\User;
use App\Orders\Services\AppOrderCharges;
use App\Orders\Services\AppOrderInvoiceService;
use App\Settlements\Services\AppOrderSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class RiderController
{
    public function profile(Request $request): JsonResponse
    {
        if ($error = $this->requireRider($request)) {
            return $error;
        }

        /** @var Rider $rider */
        $rider = $request->user()->riderProfile;
        $deliveredCount = CustomerOrderDelivery::query()->where('rider_id', $rider->id)->where('status', 'delivered')->count();
        $earningsPaise = (int) CustomerOrderDelivery::query()->where('rider_id', $rider->id)->where('status', 'delivered')->sum(DB::raw('rider_fee_paise + rider_tip_paise'));

        return response()->json([
            'data' => [
                'id' => (string) $rider->id,
                'name' => (string) $rider->name,
                'phone' => (string) $rider->phone,
                'vehicleType' => (string) $rider->vehicle_type,
                'payType' => (string) $rider->pay_type,
                'isOnline' => (bool) $rider->is_online,
                'deliveredCount' => $deliveredCount,
                'earningsPaise' => $earningsPaise,
                'codCashInHandPaise' => (int) $rider->cod_cash_in_hand_paise,
            ],
        ]);
    }

    public function setOnline(Request $request): JsonResponse
    {
        if ($error = $this->requireRider($request)) {
            return $error;
        }

        $validator = Validator::make($request->all(), ['isOnline' => ['required', 'boolean']]);
        if ($validator->fails()) {
            return response()->json(['error' => ['code' => 'validation_failed', 'message' => 'Invalid online state.']], 422);
        }

        /** @var Rider $rider */
        $rider = $request->user()->riderProfile;
        $rider->update(['is_online' => $request->boolean('isOnline')]);

        return $this->profile($request);
    }

    public function updateLocation(Request $request): JsonResponse
    {
        if ($error = $this->requireRider($request)) {
            return $error;
        }

        $validator = Validator::make($request->all(), [
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => ['code' => 'validation_failed', 'message' => 'Invalid coordinates.']], 422);
        }

        /** @var Rider $rider */
        $rider = $request->user()->riderProfile;
        $rider->update([
            'current_lat' => (float) $request->input('lat'),
            'current_lng' => (float) $request->input('lng'),
            'location_updated_at' => now(),
        ]);

        return response()->json(['data' => ['ok' => true]]);
    }

    public function availableOrders(Request $request): JsonResponse
    {
        if ($error = $this->requireRider($request)) {
            return $error;
        }

        // Packed or accepted orders not yet assigned to a delivery partner/rider
        $orders = CustomerOrder::query()
            ->whereIn('status', ['accepted', 'picking', 'packed'])
            ->whereDoesntHave('delivery', fn ($q) => $q->whereNotNull('rider_id')->orWhere('provider', '!=', 'own_rider'))
            ->with('items')
            ->orderByDesc('created_at')
            ->limit(25)
            ->get()
            ->map(fn (CustomerOrder $o) => $this->serializeOrder($o))
            ->values();

        return response()->json(['data' => $orders]);
    }

    public function activeOrders(Request $request): JsonResponse
    {
        if ($error = $this->requireRider($request)) {
            return $error;
        }

        /** @var Rider $rider */
        $rider = $request->user()->riderProfile;

        $orders = CustomerOrder::query()
            ->whereHas('delivery', fn ($q) => $q->where('rider_id', $rider->id)->whereIn('status', ['assigned', 'picked_up', 'arriving']))
            ->with(['items', 'delivery'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (CustomerOrder $o) => $this->serializeOrder($o))
            ->values();

        return response()->json(['data' => $orders]);
    }

    public function acceptOrder(Request $request, string $id, DeliveryDispatcher $dispatcher): JsonResponse
    {
        if ($error = $this->requireRider($request)) {
            return $error;
        }

        /** @var Rider $rider */
        $rider = $request->user()->riderProfile;

        $result = DB::transaction(function () use ($id, $rider, $dispatcher): array {
            /** @var CustomerOrder|null $order */
            $order = CustomerOrder::query()->whereKey($id)->with(['items', 'delivery'])->lockForUpdate()->first();
            if (! $order) {
                return ['error' => response()->json(['error' => ['code' => 'not_found', 'message' => 'Order not found.']], 404)];
            }

            if ($order->delivery && ($order->delivery->rider_id !== null || $order->delivery->provider !== 'own_rider')) {
                return ['error' => response()->json(['error' => ['code' => 'already_assigned', 'message' => 'Order already taken by another rider.']], 409)];
            }

            $dispatcher->dispatch($order, 'own_rider', $rider);
            $timeline = $order->timeline ?? [];
            $timeline[] = [
                'status' => 'rider_assigned',
                'label' => 'Rider assigned',
                'at' => now()->toIso8601String(),
            ];
            $order->status = 'rider_assigned';
            $order->timeline = $timeline;
            $order->save();

            return ['order' => $order->load(['items', 'delivery'])];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        return response()->json(['data' => $this->serializeOrder($result['order'])]);
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        if ($error = $this->requireRider($request)) {
            return $error;
        }

        $validator = Validator::make($request->all(), [
            'status' => ['required', 'in:picked_up,arriving,delivered'],
            'deliveryOtp' => ['required_if:status,delivered', 'string', 'max:6'],
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => ['code' => 'validation_failed', 'message' => 'Check status or delivery OTP.', 'fields' => $validator->errors()->toArray()]], 422);
        }

        /** @var Rider $rider */
        $rider = $request->user()->riderProfile;
        $next = $request->string('status')->toString();

        $result = DB::transaction(function () use ($id, $rider, $next, $request): array {
            /** @var CustomerOrder|null $order */
            $order = CustomerOrder::query()->whereKey($id)->with(['items', 'delivery'])->lockForUpdate()->first();
            if (! $order || ! $order->delivery || $order->delivery->rider_id !== $rider->id) {
                return ['error' => response()->json(['error' => ['code' => 'not_found', 'message' => 'Assigned order not found.']], 404)];
            }

            if ($next === 'delivered' && trim((string) $request->input('deliveryOtp')) !== (string) $order->delivery_otp) {
                return ['error' => response()->json(['error' => ['code' => 'invalid_otp', 'message' => 'Wrong delivery OTP. Ask the customer for the 4-digit code.']], 422)];
            }

            $labels = [
                'picked_up' => 'Out for delivery',
                'arriving' => 'Arriving soon',
                'delivered' => 'Delivered',
            ];

            $timeline = $order->timeline ?? [];
            $timeline[] = ['status' => $next, 'label' => $labels[$next], 'at' => now()->toIso8601String()];
            $order->status = $next;
            $order->timeline = $timeline;

            $deliveryUpdates = ['status' => $next];
            if ($next === 'picked_up') {
                $deliveryUpdates['picked_up_at'] = now();
            }
            if ($next === 'delivered') {
                $order->delivered_at = now();
                $deliveryUpdates['delivered_at'] = now();
                $deliveryUpdates['rider_tip_paise'] = app(AppOrderCharges::class)->riderTip($order);
                if ($order->payment_method === 'cod' && $order->payment_status === 'pending') {
                    $order->payment_status = 'paid';
                    $deliveryUpdates['cod_collected_paise'] = (int) $order->grand_total;
                    $rider->increment('cod_cash_in_hand_paise', (int) $order->grand_total);
                }
            }

            $order->save();
            $order->delivery->update($deliveryUpdates);

            return ['order' => $order->load(['items', 'delivery'])];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        // Delivered: each seller's share of the goods goes into their settlement (paid out with the weekly payouts), and
        // the GST invoices are issued.
        // A failure here must not undo the delivery the rider just confirmed; it is reported for the team instead
        if ($result['order']->status === 'delivered') {
            try {
                app(AppOrderSettlementService::class)->settleDelivered($result['order']);
            } catch (\Throwable $e) {
                report($e);
            }
            // GST invoices: each seller's for the goods, and the platform's for its fees
            try {
                app(AppOrderInvoiceService::class)->issueForDelivered($result['order']);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json(['data' => $this->serializeOrder($result['order'])]);
    }

    private function serializeOrder(CustomerOrder $order): array
    {
        $addr = $order->address_snapshot ?? [];
        $loc = $addr['location'] ?? ['lat' => 28.5706, 'lng' => 77.3261];

        return [
            'id' => (string) $order->id,
            'orderNumber' => (string) $order->order_number,
            'status' => (string) $order->status,
            'paymentMethod' => (string) $order->payment_method,
            'paymentStatus' => (string) $order->payment_status,
            'grandTotal' => (int) $order->grand_total,
            'itemCount' => (int) $order->item_count,
            'customerName' => (string) ($addr['receiverName'] ?? 'Customer'),
            'customerPhone' => (string) ($addr['receiverPhone'] ?? ''),
            'addressLine' => trim(implode(', ', array_filter([$addr['houseDetails'] ?? '', $addr['area'] ?? '', $addr['city'] ?? '']))),
            'destination' => ['lat' => (float) $loc['lat'], 'lng' => (float) $loc['lng']],
            'deliveryInstructions' => $order->delivery_instructions,
            'items' => $order->items->map(fn ($i) => [
                'name' => (string) ($i->product_snapshot['name'] ?? 'Item'),
                'variantLabel' => (string) ($i->variant_snapshot['label'] ?? ''),
                'qty' => (int) $i->qty,
            ])->values()->all(),
            'placedAt' => $order->created_at?->toIso8601String() ?? now()->toIso8601String(),
        ];
    }

    private function requireRider(Request $request): ?JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user || ! $user->isRider()) {
            return response()->json(['error' => ['code' => 'forbidden', 'message' => 'Rider access is only available for active riders.']], 403);
        }

        return null;
    }
}
