<?php

use App\Shipping\Http\Controllers\EkartWebhookController;
use App\Shipping\Http\Controllers\ShipmentLabelDownloadController;
use App\Shipping\Http\Controllers\ShiprocketWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/shipping/ekart', [EkartWebhookController::class, 'handle'])
    ->name('shipping.webhooks.ekart');

Route::post('/webhooks/shipping/shiprocket', [ShiprocketWebhookController::class, 'handle'])
    ->name('shipping.webhooks.shiprocket');

// Admins (admin guard) and the owning seller (web guard). These routes load outside the web group (the webhooks above
// must), so the label route needs the session itself or nobody is ever signed in on it
Route::middleware(['web', 'auth:web,admin'])->group(function () {
    Route::get('/shipping/shipments/{shipment}/label', [ShipmentLabelDownloadController::class, 'download'])
        ->name('shipping.shipments.label');
});
