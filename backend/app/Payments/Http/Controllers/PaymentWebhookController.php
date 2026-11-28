<?php

namespace App\Payments\Http\Controllers;

use App\Payments\Services\OnlinePaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentWebhookController
{
    public function __invoke(Request $request, string $gateway, OnlinePaymentService $payments): JsonResponse
    {
        $status = $payments->handleWebhook($gateway, $request);

        return response()->json(['ok' => $status < 300], $status);
    }
}
