<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Coupons\Contracts\CouponRedemptionInterface;
use App\Delivery\DeliveryDispatcher;
use App\Models\CustomerAddress;
use App\Models\CustomerCart;
use App\Models\CustomerCartItem;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderInvoice;
use App\Models\CustomerOrderItem;
use App\Models\CustomerOrderTransaction;
use App\Models\Listing;
use App\Models\ProductVariant;
use App\Models\User;
use App\Orders\Services\AppOrderCancellation;
use App\Orders\Services\AppOrderCharges;
use App\Payments\Enums\PaymentMethod;
use App\Payments\Services\AppOrderPaymentService;
use App\Payments\Services\PaymentSettingsService;
use DomainException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class OrderController
{
    private const STATUS_LABELS = [
        'placed' => 'Order placed',
        'accepted' => 'Accepted by store',
        'picking' => 'Packing your order',
        'packed' => 'Packed & ready',
        'rider_assigned' => 'Rider assigned',
        'picked_up' => 'Out for delivery',
        'arriving' => 'Arriving soon',
        'delivered' => 'Delivered',
        'cancelled' => 'Cancelled',
        'refunded' => 'Refunded',
    ];

    public function __construct(
        private readonly CartController $carts,
        private readonly AppOrderPaymentService $payments,
        private readonly CouponRedemptionInterface $coupons,
        private readonly AppOrderCancellation $cancellation,
        private readonly PaymentSettingsService $paymentSettings,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $encoded = $request->query('cursor');
        $cursor = is_string($encoded) && strlen($encoded) <= 512 ? Cursor::fromEncoded($encoded) : null;
        if ($encoded !== null && ! $cursor) {
            return $this->invalid(['cursor' => ['Invalid pagination cursor.']]);
        }

        $page = CustomerOrder::query()
            ->where('user_id', $user->id)
            ->with('items')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(20, ['*'], 'cursor', $cursor);

        return response()->json([
            'data' => $page->getCollection()->map(fn (CustomerOrder $order) => $this->serializeSummary($order))->values(),
            'nextCursor' => $page->nextCursor()?->encode(),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $order = $this->findUserOrder($request, $id);
        if (! $order) {
            return $this->notFound();
        }

        return response()->json(['data' => $this->serializeOrder($order)]);
    }

    public function place(Request $request): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        /** @var User $user */
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'cartVersion' => ['required', 'integer', 'min:1'],
            'addressId' => ['required', 'string'],
            'paymentMethod' => ['required', 'in:upi,card,netbanking,wallet,cod'],
            'deliveryInstructions' => ['nullable', 'string', 'max:300'],
            'dontRingBell' => ['sometimes', 'boolean'],
            'leaveAtDoor' => ['sometimes', 'boolean'],
        ]);

        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $addressId = (string) $request->input('addressId');
        $address = ctype_digit($addressId)
            ? CustomerAddress::query()->where('user_id', $user->id)->find((int) $addressId)
            : null;

        if (! $address) {
            return $this->invalid(['addressId' => ['Select a valid delivery address.']]);
        }

        $notes = [];
        if ($request->boolean('dontRingBell')) {
            $notes[] = "Don't ring the bell";
        }
        if ($request->boolean('leaveAtDoor')) {
            $notes[] = 'Leave at door';
        }
        if (filled($request->input('deliveryInstructions'))) {
            $notes[] = trim((string) $request->input('deliveryInstructions'));
        }
        $instructions = $notes !== [] ? implode('. ', $notes) : null;

        $paymentMethod = (string) $request->input('paymentMethod');
        $isCod = $paymentMethod === 'cod';
        $cart = $this->carts->resolveCart($request);
        $orderId = (string) Str::ulid();
        $orderNumber = 'SP-'.random_int(48000, 99999).strtoupper(Str::random(2));

        // Online: our server creates the gateway order for the cart's total, so the app can't change the amount. It is
        // checked again inside the transaction, against the locked cart.
        $charge = null;
        $chargedTotal = null;
        if ($isCod) {
            try {
                $this->paymentSettings->assertAllowed(PaymentMethod::CashOnDelivery, (int) $this->carts->serializeCart($cart)['bill']['grandTotal']);
            } catch (DomainException $e) {
                return $this->invalid(['paymentMethod' => [$e->getMessage()]]);
            }
        } else {
            $chargedTotal = (int) $this->carts->serializeCart($cart)['bill']['grandTotal'];
            try {
                $charge = $this->payments->openCharge($orderId, $orderNumber, $chargedTotal);
            } catch (DomainException $e) {
                return $this->error(503, 'payment_unavailable', $e->getMessage());
            }
        }

        try {
            $order = DB::transaction(function () use ($request, $user, $address, $paymentMethod, $instructions, $cart, $isCod, $orderId, $orderNumber, $charge, $chargedTotal): CustomerOrder {
                /** @var CustomerCart $lockedCart */
                $lockedCart = CustomerCart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();

                if ((int) $lockedCart->version !== (int) $request->input('cartVersion')) {
                    throw new HttpResponseException($this->error(409, 'cart_changed', 'Your cart changed. Please check it again.'));
                }

                $cartPayload = $this->carts->serializeCart($lockedCart);
                if ($cartPayload['items'] === []) {
                    throw new HttpResponseException($this->invalid(['cart' => ['Your cart is empty.']]));
                }
                if ($cartPayload['unavailableItems'] !== []) {
                    throw new HttpResponseException($this->error(409, 'out_of_stock', 'Some items are no longer available.'));
                }
                if ($chargedTotal !== null && (int) $cartPayload['bill']['grandTotal'] !== $chargedTotal) {
                    throw new HttpResponseException($this->error(409, 'cart_changed', 'Your cart changed. Please check it again.'));
                }

                // Resolve and sort by listing_id ascending so concurrent multi-item checkouts acquire locks in a consistent order (deadlock-free).
                $resolvedItems = [];
                foreach ($cartPayload['items'] as $entry) {
                    $variantId = (int) $entry['variant']['id'];
                    /** @var ProductVariant|null $variant */
                    $variant = ProductVariant::query()->with('product')->find($variantId);
                    $listing = $variant ? $this->carts->activeListingForVariant($variant) : null;

                    if (! $listing) {
                        throw new HttpResponseException($this->error(409, 'out_of_stock', "{$entry['product']['name']} is no longer available."));
                    }

                    $resolvedItems[] = ['entry' => $entry, 'listing_id' => $listing->id, 'variant_id' => $variantId];
                }
                usort($resolvedItems, fn (array $a, array $b) => $a['listing_id'] <=> $b['listing_id']);

                $orderItemsData = [];
                foreach ($resolvedItems as $resolved) {
                    $entry = $resolved['entry'];
                    $qty = (int) $entry['qty'];

                    /** @var Listing $lockedListing */
                    $lockedListing = Listing::query()->whereKey($resolved['listing_id'])->lockForUpdate()->firstOrFail();

                    // Atomic conditional decrement guarantees stock never goes negative even under concurrent requests.
                    $updated = Listing::query()
                        ->whereKey($lockedListing->id)
                        ->where('stock', '>=', $qty)
                        ->decrement('stock', $qty);

                    if ($updated === 0) {
                        $available = max(0, (int) $lockedListing->fresh()->stock);
                        $msg = $available === 0
                            ? "{$entry['product']['name']} just went out of stock."
                            : "Only {$available} left for {$entry['product']['name']}.";
                        throw new HttpResponseException($this->error(409, 'out_of_stock', $msg));
                    }

                    $orderItemsData[] = [
                        'product_id' => (int) $entry['product']['id'],
                        'product_variant_id' => $resolved['variant_id'],
                        'listing_id' => $lockedListing->id,
                        'qty' => $qty,
                        'unit_price' => (int) $entry['variant']['price'],
                        'unit_mrp' => (int) $entry['variant']['mrp'],
                        'line_total' => (int) $entry['lineTotal'],
                        'line_mrp' => (int) $entry['lineMrp'],
                        'product_snapshot' => $entry['product'],
                        'variant_snapshot' => $entry['variant'],
                    ];
                }

                $nowIso = now()->toIso8601String();
                $initialStatus = $isCod ? 'accepted' : 'placed';
                $timeline = [['status' => 'placed', 'label' => self::STATUS_LABELS['placed'], 'at' => $nowIso]];
                if ($isCod) {
                    $timeline[] = ['status' => 'accepted', 'label' => self::STATUS_LABELS['accepted'], 'at' => $nowIso];
                }

                $order = CustomerOrder::query()->create([
                    'id' => $orderId,
                    'order_number' => $orderNumber,
                    'user_id' => $user->id,
                    'store_id' => $lockedCart->store_id,
                    'status' => $initialStatus,
                    'payment_method' => $paymentMethod,
                    'payment_status' => 'pending',
                    'grand_total' => (int) $cartPayload['bill']['grandTotal'],
                    'item_count' => (int) $cartPayload['itemCount'],
                    'bill_snapshot' => $cartPayload['bill'],
                    'address_snapshot' => AddressController::serialize($address),
                    'timeline' => $timeline,
                    'delivery_otp' => (string) random_int(1000, 9999),
                    'delivery_instructions' => $instructions,
                    'razorpay_order_id' => $charge['gatewayOrderId'] ?? null,
                ]);

                foreach ($orderItemsData as $itemData) {
                    $order->items()->create($itemData);
                }

                // The cart's coupon is used up with the order (limits are checked again under the coupon's lock)
                if ($cartPayload['coupon'] !== null) {
                    $evaluation = $this->carts->lastCouponEvaluation();
                    try {
                        $redemption = $evaluation !== null
                            ? $this->coupons->redeem($evaluation, (string) $user->id, AppOrderCancellation::couponReference($orderId), AppOrderCancellation::couponReference($orderId))
                            : null;
                    } catch (DomainException) {
                        $redemption = null;
                    }
                    if ($redemption === null || ! $redemption->success) {
                        throw new HttpResponseException($this->error(409, 'coupon_unavailable', 'Your coupon can no longer be used. Please check your cart again.'));
                    }
                }

                CustomerOrderTransaction::query()->create(['customer_order_id' => $order->id] + ($charge !== null
                    ? $this->payments->chargeAttributes($charge, (int) $order->grand_total, $paymentMethod)
                    : [
                        'type' => 'cod_due',
                        'gateway' => 'cod',
                        'status' => 'pending',
                        'amount' => (int) $order->grand_total,
                        'meta' => ['payment_method' => $paymentMethod],
                    ]));

                $lockedCart->items()->delete();
                $lockedCart->coupon_code = null;
                $lockedCart->tip = 0;
                $lockedCart->version++;
                $lockedCart->save();

                return $order->load('items');
            }, attempts: 3);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        }

        return response()->json([
            'data' => [
                'order' => $this->serializeOrder($order),
                'razorpay' => $isCod ? null : $this->payments->start($order, $user),
            ],
        ], 201);
    }

    public function verifyPayment(Request $request, string $id): JsonResponse
    {
        $order = $this->findUserOrder($request, $id);
        if (! $order) {
            return $this->notFound();
        }

        $validator = Validator::make($request->all(), [
            'razorpayPaymentId' => ['required', 'string', 'max:120'],
            'razorpayOrderId' => ['required', 'string', 'max:120'],
            'razorpaySignature' => ['required', 'string', 'max:256'],
        ]);

        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $verified = $this->payments->verify(
            $order,
            $request->string('razorpayOrderId')->toString(),
            $request->string('razorpayPaymentId')->toString(),
            $request->string('razorpaySignature')->toString(),
        );
        if (! $verified) {
            return $this->error(422, 'payment_not_verified', 'We could not confirm this payment. If money was taken, it will be confirmed or returned automatically.');
        }

        /** @var CustomerOrder $updated */
        $updated = CustomerOrder::query()->with('items')->findOrFail($order->id);

        return response()->json(['data' => $this->serializeOrder($updated)]);
    }

    public function retryPayment(Request $request, string $id): JsonResponse
    {
        $order = $this->findUserOrder($request, $id);
        if (! $order) {
            return $this->notFound();
        }
        if ($order->payment_method === 'cod' || $order->payment_status === 'paid' || $order->status === 'cancelled') {
            return $this->error(409, 'payment_not_pending', 'This order does not have a pending online payment.');
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $razorpay = $this->payments->start($order, $user);
        } catch (DomainException $e) {
            return $this->error(503, 'payment_unavailable', $e->getMessage());
        }

        return response()->json([
            'data' => [
                'order' => $this->serializeOrder($order->fresh() ?? $order),
                'razorpay' => $razorpay,
            ],
        ]);
    }

    /** GET /orders/{id}/invoices: the GST invoices issued at delivery, each with a signed link to view or print. */
    public function invoices(Request $request, string $id): JsonResponse
    {
        $order = $this->findUserOrder($request, $id);
        if (! $order) {
            return $this->notFound();
        }

        $invoices = CustomerOrderInvoice::query()
            ->where('customer_order_id', $order->id)
            ->orderBy('kind')
            ->orderBy('invoice_number')
            ->get()
            ->map(fn (CustomerOrderInvoice $invoice) => [
                'id' => (string) $invoice->id,
                'kind' => $invoice->kind,
                'number' => $invoice->invoice_number,
                'date' => $invoice->invoice_date->toDateString(),
                'supplierName' => $invoice->supplier['legal_name'],
                'total' => $invoice->total,
                'url' => URL::temporarySignedRoute('app-invoices.show', now()->addDays(7), ['invoice' => $invoice->id]),
            ])
            ->values();

        return response()->json(['data' => $invoices]);
    }

    public function tracking(Request $request, string $id): JsonResponse
    {
        $order = $this->findUserOrder($request, $id);
        if (! $order) {
            return $this->notFound();
        }

        $order->load('delivery.rider');
        $dest = $order->address_snapshot['location'] ?? ['lat' => 28.5706, 'lng' => 77.3261];
        $eta = in_array($order->status, ['delivered', 'cancelled', 'refunded'], true) ? null : 9;
        $rider = $order->delivery ? app(DeliveryDispatcher::class)->trackingRider($order->delivery) : null;

        return response()->json([
            'data' => [
                'orderId' => (string) $order->id,
                'status' => $order->status,
                'statusLabel' => self::STATUS_LABELS[$order->status] ?? ucfirst($order->status),
                'etaMinutes' => $eta,
                'store' => ['lat' => 28.5672, 'lng' => 77.3210],
                'destination' => ['lat' => (float) $dest['lat'], 'lng' => (float) $dest['lng']],
                'rider' => $rider,
            ],
        ]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $order = $this->findUserOrder($request, $id);
        if (! $order) {
            return $this->notFound();
        }

        $validator = Validator::make($request->all(), [
            'reasonCode' => ['required', 'in:ordered_by_mistake,changed_mind,delivery_too_slow,wrong_address,other'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $cancelled = $this->cancellation->cancel($order, $request->string('reasonCode')->toString(), $request->input('note'));
        if ($cancelled === null) {
            return $this->error(409, 'cannot_cancel', 'This order can no longer be cancelled.');
        }

        return response()->json(['data' => $this->serializeOrder($cancelled)]);
    }

    public function reorder(Request $request, string $id): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $order = $this->findUserOrder($request, $id);
        if (! $order) {
            return $this->notFound();
        }

        $cart = $this->carts->resolveCart($request);

        DB::transaction(function () use ($order, $cart): void {
            /** @var CustomerCart $lockedCart */
            $lockedCart = CustomerCart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();

            foreach ($order->items as $item) {
                $variant = ProductVariant::query()->with('product')->find($item->product_variant_id);
                $listing = $variant ? $this->carts->activeListingForVariant($variant) : null;
                if (! $listing || $listing->stock <= 0) {
                    continue;
                }

                $existing = CustomerCartItem::query()
                    ->where('customer_cart_id', $lockedCart->id)
                    ->where('product_variant_id', $variant->id)
                    ->first();

                $desired = ($existing?->qty ?? 0) + $item->qty;
                $capped = min($desired, $listing->maxPerOrder(), $listing->stock);

                if ($capped > 0) {
                    CustomerCartItem::query()->updateOrCreate(
                        [
                            'customer_cart_id' => $lockedCart->id,
                            'product_variant_id' => $variant->id,
                        ],
                        ['qty' => $capped]
                    );
                }
            }

            $lockedCart->version++;
            $lockedCart->save();
        });

        $cart->refresh();

        return response()->json(['data' => $this->carts->serializeCart($cart)]);
    }

    public function rate(Request $request, string $id): Response|JsonResponse
    {
        $order = $this->findUserOrder($request, $id);
        if (! $order) {
            return $this->notFound();
        }

        $validator = Validator::make($request->all(), [
            'deliveryRating' => ['required', 'integer', 'between:1,5'],
            'itemsRating' => ['sometimes', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $order->update([
            'delivery_rating' => (int) $request->input('deliveryRating'),
            'items_rating' => $request->has('itemsRating') ? (int) $request->input('itemsRating') : null,
            'rating_comment' => $request->input('comment'),
        ]);

        return response()->noContent();
    }

    private function findUserOrder(Request $request, string $id): ?CustomerOrder
    {
        /** @var User $user */
        $user = $request->user();

        return CustomerOrder::query()
            ->where('user_id', $user->id)
            ->whereKey($id)
            ->with('items')
            ->first();
    }

    private function serializeSummary(CustomerOrder $order): array
    {
        $thumbnails = $order->items
            ->take(4)
            ->map(fn (CustomerOrderItem $item) => $item->product_snapshot['image'] ?? ['url' => asset('catalog-placeholder.png'), 'thumbUrl' => asset('catalog-placeholder.png'), 'alt' => 'Item'])
            ->values()
            ->all();

        return [
            'id' => (string) $order->id,
            'number' => $order->order_number,
            'status' => $order->status,
            'statusLabel' => self::STATUS_LABELS[$order->status] ?? ucfirst($order->status),
            'placedAt' => $order->created_at?->toIso8601String() ?? now()->toIso8601String(),
            'deliveredAt' => $order->delivered_at?->toIso8601String(),
            'grandTotal' => (int) $order->grand_total,
            'itemCount' => (int) $order->item_count,
            'thumbnails' => $thumbnails,
            'canReorder' => $order->items->isNotEmpty(),
        ];
    }

    private function serializeOrder(CustomerOrder $order): array
    {
        $items = $order->items->map(fn (CustomerOrderItem $item) => [
            'product' => $item->product_snapshot,
            'variant' => $item->variant_snapshot,
            'qty' => (int) $item->qty,
            'lineTotal' => (int) $item->line_total,
            'lineMrp' => (int) $item->line_mrp,
        ])->values()->all();

        $canCancel = in_array($order->status, ['placed', 'accepted', 'picking'], true);
        $canRate = $order->status === 'delivered' && $order->delivery_rating === null;

        return [
            ...$this->serializeSummary($order),
            'items' => $items,
            'bill' => $order->bill_snapshot,
            'platformFees' => app(AppOrderCharges::class)->platformFees($order),
            'address' => $order->address_snapshot,
            'paymentMethod' => $order->payment_method,
            'paymentStatus' => $order->payment_status,
            'deliveryOtp' => $order->delivery_otp,
            'deliveryInstructions' => $order->delivery_instructions,
            'timeline' => $order->timeline ?? [],
            'canCancel' => $canCancel,
            'canRate' => $canRate,
            'invoiceUrl' => null,
            'refund' => $this->serializeRefund($order),
        ];
    }

    /**
     * Money given back on the order (cancelled, or items refunded after delivery): done once every refund is paid.
     *
     * @return array{amount: int, status: string, toMethod: string}|null
     */
    private function serializeRefund(CustomerOrder $order): ?array
    {
        $refunds = CustomerOrderTransaction::query()
            ->where('customer_order_id', $order->id)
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
            'toMethod' => $order->payment_method === 'cod' || $manual ? 'UPI / bank transfer' : strtoupper($order->payment_method),
        ];
    }

    private function requireStore(Request $request): ?JsonResponse
    {
        return filled($request->header('X-Store-Id')) ? null : $this->invalid(['X-Store-Id' => ['Select a delivery store.']]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['error' => ['code' => 'not_found', 'message' => 'Order not found.']], 404);
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function invalid(array $fields): JsonResponse
    {
        return response()->json(['error' => [
            'code' => 'validation_failed',
            'message' => 'Please check the highlighted fields.',
            'fields' => $fields,
        ]], 422);
    }
}
