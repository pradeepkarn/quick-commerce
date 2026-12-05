<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Requests\Api\V1\CartApplyCouponRequest;
use App\Http\Requests\Api\V1\CartSetAddressRequest;
use App\Http\Requests\Api\V1\CartSetItemRequest;
use App\Http\Requests\Api\V1\CartSetTipRequest;
use App\Http\Resources\Api\V1\CartResource;
use App\Models\CustomerCart;
use App\Models\User;
use App\Orders\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CartController
{
    public function __construct(
        private readonly CartService $carts,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return (new CartResource($this->carts->serializeCart($this->carts->resolveCart($request))))->response();
    }

    public function setItem(CartSetItemRequest $request, string $variantId): JsonResponse
    {
        return (new CartResource($this->carts->mutate($request, fn (CustomerCart $cart) => $this->carts->setItem($cart, $variantId, (int) $request->input('qty')))))->response();
    }

    public function clear(Request $request): JsonResponse
    {
        return (new CartResource($this->carts->mutate($request, $this->carts->clear(...))))->response();
    }

    public function applyCoupon(CartApplyCouponRequest $request): JsonResponse
    {
        return (new CartResource($this->carts->mutate($request, fn (CustomerCart $cart) => $this->carts->applyCoupon($cart, (string) $request->input('code')))))->response();
    }

    public function removeCoupon(Request $request): JsonResponse
    {
        return (new CartResource($this->carts->mutate($request, $this->carts->removeCoupon(...))))->response();
    }

    public function setTip(CartSetTipRequest $request): JsonResponse
    {
        return (new CartResource($this->carts->mutate($request, fn (CustomerCart $cart) => $this->carts->setTip($cart, (int) $request->input('tip')))))->response();
    }

    public function setAddress(CartSetAddressRequest $request): JsonResponse
    {
        $user = $request->user();

        return (new CartResource($this->carts->mutate($request, fn (CustomerCart $cart) => $this->carts->setAddress(
            $cart,
            $user instanceof User ? $user : null,
            (string) $request->input('addressId', ''),
        ))))->response();
    }

    public function coupons(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->carts->coupons($this->carts->resolveCart($request))]);
    }
}
