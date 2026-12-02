<?php

namespace App\Payments\Http\Controllers;

use App\Payments\Services\PaymentWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentWebhookController
{
    public function __invoke(Request $request, string $gateway, PaymentWebhookService $webhooks): JsonResponse
    {
        $status = $webhooks->handle($gateway, $request);

        return response()->json(['ok' => $status < 300], $status);
    }
}
