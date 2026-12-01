<?php

use App\Payments\Http\Controllers\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

// Gateway webhooks: no session, CSRF-exempt (bootstrap/app.php), signature checked by the driver
Route::post('/webhooks/payments/{gateway}', PaymentWebhookController::class)
    ->where('gateway', '[a-z0-9_]+')
    ->middleware('throttle:120,1')
    ->name('payments.webhook');
