<?php

use App\Http\Controllers\Api\V1\Customer\AuthController;
use App\Http\Controllers\Api\V1\Customer\RiderController;
use Illuminate\Support\Facades\Route;

Route::middleware('customer.api.token:rider,optional')->group(function () {
    Route::post('auth/otp/send', [AuthController::class, 'sendOtp'])->middleware('throttle:30,1')->name('auth.otp.send');
    Route::post('auth/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:30,1')->name('auth.otp.verify');
});

Route::middleware('customer.api.token:rider,required')->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::get('me', [AuthController::class, 'me'])->name('me.show');
    Route::patch('me', [AuthController::class, 'updateMe'])->name('me.update');
    Route::get('profile', [RiderController::class, 'profile'])->name('profile');
    Route::post('online', [RiderController::class, 'setOnline'])->name('online');
    Route::post('location', [RiderController::class, 'updateLocation'])->name('location');
    Route::get('orders/available', [RiderController::class, 'availableOrders'])->name('orders.available');
    Route::get('orders/active', [RiderController::class, 'activeOrders'])->name('orders.active');
    Route::post('orders/{id}/accept', [RiderController::class, 'acceptOrder'])->name('orders.accept');
    Route::post('orders/{id}/status', [RiderController::class, 'updateStatus'])->name('orders.status');
});
