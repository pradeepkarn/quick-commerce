<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Requests\Api\V1\OrderCancelRequest;
use App\Http\Requests\Api\V1\OrderPlaceRequest;
use App\Http\Requests\Api\V1\OrderRateRequest;
use App\Http\Requests\Api\V1\OrderVerifyPaymentRequest;
use App\Http\Resources\Api\V1\CartResource;
use App\Http\Resources\Api\V1\OrderDetailResource;
use App\Http\Resources\Api\V1\OrderSummaryResource;
use App\Models\CustomerOrder;
use App\Models\User;
use App\Orders\Services\AppOrderCancellation;
use App\Orders\Services\CartService;
use App\Orders\Services\CheckoutService;
use App\Orders\Services\CustomerOrderQuery;
use App\Payments\Services\AppOrderPaymentService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class OrderController
{
    public function __construct(
        private readonly CustomerOrderQuery $queries,
        private readonly CheckoutService $checkout,
        private readonly CartService $carts,
        private readonly AppOrderPaymentService $payments,
        private readonly AppOrderCancellation $cancellation,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $page = $this->queries->paginateForUser($this->user($request), $request->query('cursor'));

        return response()->json([
            'data' => OrderSummaryResource::collection($page->getCollection())->resolve($request),
            'nextCursor' => $page->nextCursor()?->encode(),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $order = $this->queries->findForUser($this->user($request), $id);

        return (new OrderDetailResource($order))->response();
    }

    public function place(OrderPlaceRequest $request): JsonResponse
    {
        $result = $this->checkout->place($request, $this->user($request), $request->validated());

        return response()->json([
            'data' => [
                'order' => (new OrderDetailResource($result['order']))->resolve($request),
                'razorpay' => $result['razorpay'],
            ],
        ], 201);
    }

    public function verifyPayment(OrderVerifyPaymentRequest $request, string $id): JsonResponse
    {
        $order = $this->queries->findForUser($this->user($request), $id);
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

        return (new OrderDetailResource($updated))->response();
    }

    public function retryPayment(Request $request, string $id): JsonResponse
    {
        $order = $this->queries->findForUser($this->user($request), $id);
        if ($order->payment_method === 'cod' || $order->payment_status === 'paid' || $order->status === 'cancelled') {
            return $this->error(409, 'payment_not_pending', 'This order does not have a pending online payment.');
        }

        try {
            $razorpay = $this->payments->start($order, $this->user($request));
        } catch (DomainException $e) {
            return $this->error(503, 'payment_unavailable', $e->getMessage());
        }

        return response()->json([
            'data' => [
                'order' => (new OrderDetailResource($order->fresh() ?? $order))->resolve($request),
                'razorpay' => $razorpay,
            ],
        ]);
    }

    public function invoices(Request $request, string $id): JsonResponse
    {
        $order = $this->queries->findForUser($this->user($request), $id);

        return response()->json(['data' => $this->queries->invoices($order)]);
    }

    public function tracking(Request $request, string $id): JsonResponse
    {
        $order = $this->queries->findForUser($this->user($request), $id);

        return response()->json(['data' => $this->queries->tracking($order)]);
    }

    public function cancel(OrderCancelRequest $request, string $id): JsonResponse
    {
        $order = $this->queries->findForUser($this->user($request), $id);
        $cancelled = $this->cancellation->cancel($order, $request->string('reasonCode')->toString(), $request->input('note'));

        return $cancelled
            ? (new OrderDetailResource($cancelled))->response()
            : $this->error(409, 'cannot_cancel', 'This order can no longer be cancelled.');
    }

    public function reorder(Request $request, string $id): JsonResponse
    {
        $order = $this->queries->findForUser($this->user($request), $id);
        $cart = $this->carts->resolveCart($request);

        return (new CartResource($this->carts->reorder($cart, $order)))->response();
    }

    public function rate(OrderRateRequest $request, string $id): Response
    {
        $order = $this->queries->findForUser($this->user($request), $id);
        $order->update([
            'delivery_rating' => (int) $request->input('deliveryRating'),
            'items_rating' => $request->has('itemsRating') ? (int) $request->input('itemsRating') : null,
            'rating_comment' => $request->input('comment'),
        ]);

        return response()->noContent();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
