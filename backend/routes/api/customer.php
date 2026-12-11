<?php

use App\Http\Controllers\Api\V1\Customer\AddressController;
use App\Http\Controllers\Api\V1\Customer\AppConfigController;
use App\Http\Controllers\Api\V1\Customer\AuthController;
use App\Http\Controllers\Api\V1\Customer\CartController;
use App\Http\Controllers\Api\V1\Customer\CatalogController;
use App\Http\Controllers\Api\V1\Customer\GeoController;
use App\Http\Controllers\Api\V1\Customer\OrderController;
use App\Http\Controllers\Api\V1\Customer\ServiceabilityController;
use Illuminate\Support\Facades\Route;

Route::middleware('customer.api.token:customer,optional')->group(function () {
    Route::get('serviceability', ServiceabilityController::class)->name('serviceability');
    Route::get('stores/nearby', [ServiceabilityController::class, 'nearby'])->name('stores.nearby');
    Route::get('app/config', AppConfigController::class)->name('app.config');
    Route::middleware('throttle:60,1')->group(function () {
        Route::get('geo/reverse', [GeoController::class, 'reverse'])->name('geo.reverse');
        Route::get('geo/autocomplete', [GeoController::class, 'autocomplete'])->name('geo.autocomplete');
        Route::get('geo/place/{placeId}', [GeoController::class, 'place'])->where('placeId', '[A-Za-z0-9_:\-.]{1,200}')->name('geo.place');
    });
    Route::get('categories', [CatalogController::class, 'categories'])->name('categories.index');
    Route::get('categories/{id}/products', [CatalogController::class, 'categoryProducts'])->name('categories.products');
    Route::get('products/{id}', [CatalogController::class, 'product'])->name('products.show');
    Route::get('home', [CatalogController::class, 'home'])->name('home');
    Route::get('collections/{id}', [CatalogController::class, 'collection'])->name('collections.show');
    Route::get('search', [CatalogController::class, 'search'])->name('search');
    Route::get('search/suggest', [CatalogController::class, 'suggestions'])->name('search.suggest');
    Route::get('search/trending', [CatalogController::class, 'trending'])->name('search.trending');
    Route::get('cart', [CartController::class, 'show'])->name('cart.show');
    Route::put('cart/items/{variantId}', [CartController::class, 'setItem'])->name('cart.items.set');
    Route::delete('cart', [CartController::class, 'clear'])->name('cart.clear');
    Route::post('auth/otp/send', [AuthController::class, 'sendOtp'])->middleware('throttle:30,1')->name('auth.otp.send');
    Route::post('auth/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:30,1')->name('auth.otp.verify');
    Route::post('auth/email/send', [AuthController::class, 'sendEmailCode'])->middleware('throttle:30,1')->name('auth.email.send');
    Route::post('auth/email/verify', [AuthController::class, 'verifyEmailCode'])->middleware('throttle:30,1')->name('auth.email.verify');
    Route::post('auth/google', [AuthController::class, 'googleSignIn'])->middleware('throttle:30,1')->name('auth.google');
});

Route::middleware('customer.api.token:customer,required')->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::get('me', [AuthController::class, 'me'])->name('me.show');
    Route::patch('me', [AuthController::class, 'updateMe'])->name('me.update');
    Route::delete('me', [AuthController::class, 'destroyMe'])->middleware('throttle:5,1')->name('me.destroy');
    Route::post('me/seller-apply-link', [AuthController::class, 'sellerApplyLink'])->middleware('throttle:10,1')->name('me.seller-apply-link');
    Route::get('coupons', [CartController::class, 'coupons'])->name('coupons.index');
    Route::post('cart/coupon', [CartController::class, 'applyCoupon'])->name('cart.coupon.apply');
    Route::delete('cart/coupon', [CartController::class, 'removeCoupon'])->name('cart.coupon.remove');
    Route::put('cart/tip', [CartController::class, 'setTip'])->name('cart.tip.set');
    Route::put('cart/address', [CartController::class, 'setAddress'])->name('cart.address.set');
    Route::get('addresses', [AddressController::class, 'index'])->name('addresses.index');
    Route::post('addresses', [AddressController::class, 'store'])->name('addresses.store');
    Route::patch('addresses/{id}', [AddressController::class, 'update'])->name('addresses.update');
    Route::delete('addresses/{id}', [AddressController::class, 'destroy'])->name('addresses.destroy');
    Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
    Route::post('orders', [OrderController::class, 'place'])->name('orders.place');
    Route::get('orders/{id}', [OrderController::class, 'show'])->name('orders.show');
    Route::get('orders/{id}/tracking', [OrderController::class, 'tracking'])->name('orders.tracking');
    Route::get('orders/{id}/invoices', [OrderController::class, 'invoices'])->name('orders.invoices');
    Route::post('orders/{id}/payment/verify', [OrderController::class, 'verifyPayment'])->name('orders.payment.verify');
    Route::post('orders/{id}/payment/retry', [OrderController::class, 'retryPayment'])->name('orders.payment.retry');
    Route::post('orders/{id}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
    Route::post('orders/{id}/reorder', [OrderController::class, 'reorder'])->name('orders.reorder');
    Route::post('orders/{id}/rating', [OrderController::class, 'rate'])->name('orders.rating');
});
