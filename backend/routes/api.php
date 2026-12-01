<?php

use App\Http\Controllers\Api\V1\Customer\AddressController;
use App\Http\Controllers\Api\V1\Customer\AppConfigController;
use App\Http\Controllers\Api\V1\Customer\AuthController;
use App\Http\Controllers\Api\V1\Customer\CartController;
use App\Http\Controllers\Api\V1\Customer\CatalogController;
use App\Http\Controllers\Api\V1\Customer\OrderController;
use App\Http\Controllers\Api\V1\Customer\RiderController;
use App\Http\Controllers\Api\V1\Customer\SellerController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/customer')
    ->name('api.v1.customer.')
    ->group(function () {
        Route::middleware('customer.api.token:optional')->group(function () {
            Route::get('app/config', AppConfigController::class)->name('app.config');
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
        });

        Route::middleware('customer.api.token:required')->group(function () {
            Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
            Route::get('me', [AuthController::class, 'me'])->name('me.show');
            Route::patch('me', [AuthController::class, 'updateMe'])->name('me.update');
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

            Route::prefix('seller')->name('seller.')->group(function () {
                Route::get('dashboard', [SellerController::class, 'dashboard'])->name('dashboard');
                Route::get('orders', [SellerController::class, 'orders'])->name('orders.index');
                Route::post('orders/{id}/advance', [SellerController::class, 'advanceOrder'])->name('orders.advance');
                Route::get('product-types', [SellerController::class, 'productTypes'])->name('product-types');
                Route::get('products', [SellerController::class, 'products'])->name('products.index');
                Route::post('products', [SellerController::class, 'createProduct'])->name('products.store');
                Route::get('products/barcode/{code}', [SellerController::class, 'barcode'])->name('products.barcode');
                Route::patch('listings/{id}', [SellerController::class, 'updateListing'])->name('listings.update');
            });

            Route::prefix('rider')->name('rider.')->group(function () {
                Route::get('profile', [RiderController::class, 'profile'])->name('profile');
                Route::post('online', [RiderController::class, 'setOnline'])->name('online');
                Route::post('location', [RiderController::class, 'updateLocation'])->name('location');
                Route::get('orders/available', [RiderController::class, 'availableOrders'])->name('orders.available');
                Route::get('orders/active', [RiderController::class, 'activeOrders'])->name('orders.active');
                Route::post('orders/{id}/accept', [RiderController::class, 'acceptOrder'])->name('orders.accept');
                Route::post('orders/{id}/status', [RiderController::class, 'updateStatus'])->name('orders.status');
            });
        });
    });
