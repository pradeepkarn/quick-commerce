<?php

use App\Http\Controllers\Api\V1\Customer\AuthController;
use App\Http\Controllers\Api\V1\Customer\SellerController;
use App\Http\Controllers\Api\V1\Seller\BillingController;
use App\Http\Controllers\Api\V1\Seller\CatalogueReportController;
use App\Http\Controllers\Api\V1\Seller\OnboardingController;
use App\Http\Controllers\Api\V1\Seller\PayoutController;
use App\Http\Controllers\Api\V1\Seller\PhotoReadController;
use App\Http\Controllers\Api\V1\Seller\RiderController;
use App\Http\Controllers\Api\V1\Seller\StoreController;
use App\Http\Controllers\Api\V1\Seller\StoreStaffController;
use App\Http\Middleware\ResolveMerchantContext;
use Illuminate\Support\Facades\Route;

Route::middleware('customer.api.token:seller,optional')->group(function () {
    Route::post('auth/otp/send', [AuthController::class, 'sendOtp'])->middleware('throttle:30,1')->name('auth.otp.send');
    Route::post('auth/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:30,1')->name('auth.otp.verify');
    // Email and password from the seller website (seller app only; customers and riders use OTP)
    Route::post('auth/login', [AuthController::class, 'passwordLogin'])->middleware('throttle:30,1')->name('auth.login');
    // "Sign in with Google": existing sellers and store staff only, matched by Google account or confirmed email
    Route::post('auth/google', [AuthController::class, 'googleSignIn'])->middleware('throttle:30,1')->name('auth.google');
});

Route::middleware(['customer.api.token:seller,required', ResolveMerchantContext::class])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::get('me', [AuthController::class, 'me'])->name('me.show');
    Route::patch('me', [AuthController::class, 'updateMe'])->name('me.update');
    Route::get('stores', StoreController::class)->name('stores.index');
    Route::get('onboarding', OnboardingController::class)->name('onboarding');
    Route::get('payouts', PayoutController::class)->middleware('seller.can:manage_finance')->name('payouts');
    Route::get('billing', BillingController::class)->middleware('seller.can:manage_finance')->name('billing');
    Route::get('dashboard', [SellerController::class, 'dashboard'])->middleware('seller.can:view_reports')->name('dashboard');
    Route::get('orders', [SellerController::class, 'orders'])->middleware('seller.can:view_orders')->name('orders.index');
    Route::post('orders/{id}/advance', [SellerController::class, 'advanceOrder'])->middleware('seller.can:fulfil_orders')->name('orders.advance');

    Route::middleware('seller.can:manage_catalog')->group(function () {
        Route::get('product-types', [SellerController::class, 'productTypes'])->name('product-types');
        Route::get('products', [SellerController::class, 'products'])->name('products.index');
        Route::post('products', [SellerController::class, 'createProduct'])->name('products.store');
        // Snap to add: AI reads pack photos into the create form (T6)
        Route::get('products/read-photos', [PhotoReadController::class, 'status'])->name('products.read-photos.status');
        Route::post('products/read-photos', [PhotoReadController::class, 'read'])->middleware('throttle:20,1')->name('products.read-photos');
        Route::get('products/barcode/{code}', [SellerController::class, 'barcode'])->name('products.barcode');
        Route::get('products/{id}', [SellerController::class, 'showProduct'])->whereNumber('id')->name('products.show');
        Route::patch('products/{id}', [SellerController::class, 'updateProduct'])->whereNumber('id')->name('products.update');
        // The shared catalogue a store lists from (docs/prompts/catalogue-templates.md, T1)
        Route::get('catalogue', [SellerController::class, 'catalogue'])->name('catalogue.index');
        // "Something wrong?" reports on shared catalogue details (T5)
        Route::get('catalogue/reports', [CatalogueReportController::class, 'index'])->name('catalogue.reports.index');
        Route::post('catalogue/{productId}/reports', [CatalogueReportController::class, 'store'])->whereNumber('productId')->middleware('throttle:10,1')->name('catalogue.reports.store');
        Route::post('listings', [SellerController::class, 'addListing'])->name('listings.store');
        Route::patch('listings/{id}', [SellerController::class, 'updateListing'])->name('listings.update');
        Route::post('listings/{id}/photos', [SellerController::class, 'uploadListingPhotos'])->whereNumber('id')->name('listings.photos.store');
        Route::delete('listings/{id}/photos/{photoId}', [SellerController::class, 'deleteListingPhoto'])->whereNumber('id')->whereNumber('photoId')->name('listings.photos.destroy');
    });

    Route::middleware('seller.can:manage_riders')->group(function () {
        Route::get('riders', [RiderController::class, 'index'])->name('riders.index');
        Route::post('riders', [RiderController::class, 'store'])->name('riders.store');
        Route::delete('riders/{riderId}', [RiderController::class, 'destroy'])->name('riders.destroy');
    });

    Route::middleware('seller.can:manage_staff')->group(function () {
        Route::get('stores/{storeId}/staff', [StoreStaffController::class, 'index'])->name('stores.staff.index');
        Route::post('stores/{storeId}/staff', [StoreStaffController::class, 'store'])->name('stores.staff.store');
        Route::delete('stores/{storeId}/staff/{userId}', [StoreStaffController::class, 'destroy'])->name('stores.staff.destroy');
    });
});
