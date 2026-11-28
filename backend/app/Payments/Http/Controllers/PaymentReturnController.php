<?php

namespace App\Payments\Http\Controllers;

use App\Orders\Models\Order;
use App\Payments\Services\OnlinePaymentService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PaymentReturnController
{
    public function __invoke(Request $request, string $order, OnlinePaymentService $payments): RedirectResponse
    {
        /** @var Order $orderModel */
        $orderModel = Order::where('order_number', $order)->firstOrFail();
        Gate::authorize('view', $orderModel);

        try {
            $paid = $payments->handleReturn($orderModel, $request->only(['razorpay_payment_id', 'razorpay_order_id', 'razorpay_signature']));
        } catch (DomainException $e) {
            return redirect()->route('orders.pay', ['order' => $orderModel->order_number])->with('payment_error', $e->getMessage());
        }

        if (! $paid) {
            return redirect()->route('orders.pay', ['order' => $orderModel->order_number])
                ->with('payment_error', 'We have not received the money yet. If it was taken from your account, this page will update within a few minutes.');
        }

        return redirect()->route('orders.success', ['order' => $orderModel->order_number]);
    }
}
