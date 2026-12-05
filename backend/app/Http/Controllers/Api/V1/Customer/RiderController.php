<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Delivery\Services\RiderService;
use App\Http\Requests\Api\V1\RiderSetOnlineRequest;
use App\Http\Requests\Api\V1\RiderUpdateLocationRequest;
use App\Http\Requests\Api\V1\RiderUpdateOrderStatusRequest;
use App\Http\Resources\Api\V1\RiderOrderResource;
use App\Models\Rider;
use App\Models\User;
use App\Orders\Exceptions\OrderTransitionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RiderController
{
    public function __construct(
        private readonly RiderService $riders,
    ) {}

    public function profile(Request $request): JsonResponse
    {
        return $this->riders->profileResource($this->rider($request))->response();
    }

    public function setOnline(RiderSetOnlineRequest $request): JsonResponse
    {
        return $this->riders->setOnline($this->rider($request), $request->boolean('isOnline'))->response();
    }

    public function updateLocation(RiderUpdateLocationRequest $request): JsonResponse
    {
        $this->riders->updateLocation($this->rider($request), (float) $request->input('lat'), (float) $request->input('lng'));

        return response()->json(['data' => ['ok' => true]]);
    }

    public function availableOrders(Request $request): JsonResponse
    {
        return RiderOrderResource::collection($this->riders->availableOrders($this->rider($request)))->response();
    }

    public function activeOrders(Request $request): JsonResponse
    {
        return RiderOrderResource::collection($this->riders->activeOrders($this->rider($request)))->response();
    }

    public function acceptOrder(Request $request, string $id): JsonResponse
    {
        try {
            $order = $this->riders->acceptOrder($this->rider($request), $id);
        } catch (OrderTransitionException $e) {
            return response()->json(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->httpStatus);
        }

        return $order
            ? (new RiderOrderResource($order))->response()
            : response()->json(['error' => ['code' => 'not_found', 'message' => 'Order not found.']], 404);
    }

    public function updateStatus(RiderUpdateOrderStatusRequest $request, string $id): JsonResponse
    {
        try {
            $order = $this->riders->updateStatus(
                $this->rider($request),
                $id,
                $request->string('status')->toString(),
                $request->input('deliveryOtp'),
            );
        } catch (OrderTransitionException $e) {
            return response()->json(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->httpStatus);
        }

        return $order
            ? (new RiderOrderResource($order))->response()
            : response()->json(['error' => ['code' => 'not_found', 'message' => 'Assigned order not found.']], 404);
    }

    private function rider(Request $request): Rider
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->riderProfile !== null, 403);

        return $user->riderProfile;
    }
}
