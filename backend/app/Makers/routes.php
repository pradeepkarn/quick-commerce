<?php

use App\Http\Middleware\AuthenticateAdminSession;
use App\Http\Middleware\EnsureAdminIsActive;
use App\Http\Middleware\EnsureAdminPasswordChanged;
use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\Http\MakerDocumentController;
use App\Makers\Http\MakerFileController;
use App\Makers\Http\MakerSessionController;
use Illuminate\Support\Facades\Route;

/*
 * Artisan makers (docs/prompts/artisan-makers.md). Loaded only while ARTISAN_MAKERS_ENABLED is on.
 */

Route::middleware('web')->group(function () {
    Route::livewire('sell-handmade', 'pages::storefront.sell-handmade')->name('makers.sign-up')->middleware('throttle:60,1');
    Route::livewire('makers/{slug}', 'pages::storefront.maker-show')->name('makers.show')->where('slug', '[a-z0-9-]+');
});

// A4a: the maker's own page, signed in with mobile and PIN (the `maker` guard)
Route::middleware('web')->prefix('maker')->name('maker.')->group(function () {
    Route::livewire('login', 'pages::maker.login')->name('login')->middleware('throttle:60,1');
    Route::post('language/{lang}', [MakerSessionController::class, 'language'])->name('language')->where('lang', '[a-z]{2}');
    Route::post('logout', [MakerSessionController::class, 'logout'])->name('logout');
    Route::livewire('pin', 'pages::maker.pin')->name('pin')->middleware(EnsureMakerSignedIn::class.':pin');
    Route::middleware(EnsureMakerSignedIn::class)->group(function () {
        Route::livewire('/', 'pages::maker.home')->name('home');
        // A4b: their own products
        Route::livewire('products', 'pages::maker.products')->name('products');
        Route::livewire('products/new', 'pages::maker.product-form')->name('products.new');
        Route::livewire('products/{submission}', 'pages::maker.product-form')->name('products.edit')->whereNumber('submission');
        Route::livewire('on-sale/{link}', 'pages::maker.on-sale')->name('on-sale')->whereNumber('link');
        Route::get('photos/{submission}/{index}', [MakerSessionController::class, 'photo'])->name('photo')->whereNumber(['submission', 'index']);
        // A4c: orders to make and money
        Route::livewire('orders', 'pages::maker.orders')->name('orders');
        Route::livewire('orders/{purchaseOrder}', 'pages::maker.order')->name('orders.show')->whereNumber('purchaseOrder');
        Route::livewire('money', 'pages::maker.money')->name('money');
        // A5b: their pickup address
        Route::livewire('pickup', 'pages::maker.pickup')->name('pickup');
        Route::livewire('shipping-check', 'pages::maker.shipping-check')->name('shipping-check');
        // U1: the "Me" tab
        Route::livewire('me', 'pages::maker.me')->name('me');
        Route::get('documents/voucher/{purchaseOrder}', [MakerDocumentController::class, 'makerVoucher'])->name('voucher')->whereNumber('purchaseOrder');
        Route::get('documents/debit-note/{entry}', [MakerDocumentController::class, 'makerDebitNote'])->name('debit-note')->whereNumber('entry');
        // A5c: the label and tax invoice of a package they ship themselves
        Route::get('documents/label/{purchaseOrder}', [MakerDocumentController::class, 'makerPackageLabel'])->name('package-label')->whereNumber('purchaseOrder');
        Route::get('documents/invoice/{purchaseOrder}', [MakerDocumentController::class, 'makerPackageInvoice'])->name('package-invoice')->whereNumber('purchaseOrder');
    });
});

Route::middleware(['web', 'auth:admin', EnsureAdminIsActive::class, AuthenticateAdminSession::class, EnsureAdminPasswordChanged::class])
    ->prefix((string) config('admin.path', 'admin'))
    ->name('admin.')
    ->group(function () {
        Route::livewire('makers', 'pages::admin.makers.index')->name('makers.index')->middleware('can:makers.view');
        Route::livewire('makers/rates', 'pages::admin.makers.rates')->name('makers.rates')->middleware('can:makers.view');
        Route::livewire('makers/purchase-orders', 'pages::admin.makers.purchase-orders')->name('makers.purchase-orders.index')->middleware('can:makers.view');
        Route::livewire('makers/purchase-orders/{purchaseOrder}', 'pages::admin.makers.purchase-order-show')->name('makers.purchase-orders.show')->middleware('can:makers.view');
        Route::get('makers/purchase-orders/{purchaseOrder}/voucher', [MakerDocumentController::class, 'voucher'])->name('makers.voucher')->middleware('can:makers.manage');
        Route::get('makers/debit-notes/{entry}', [MakerDocumentController::class, 'debitNote'])->name('makers.debit-note')->middleware('can:makers.manage');
        Route::livewire('makers/products', 'pages::admin.makers.products')->name('makers.products.index')->middleware('can:makers.view');
        Route::livewire('makers/products/{submission}', 'pages::admin.makers.product-review')->name('makers.products.show')->middleware('can:makers.view');
        Route::get('makers/products/{submission}/photos/{index}', [MakerFileController::class, 'submissionPhoto'])->whereNumber('index')->name('makers.submission-photo')->middleware('can:makers.view');
        Route::livewire('makers/{maker}', 'pages::admin.makers.show')->name('makers.show')->middleware('can:makers.view');
        Route::get('makers/{maker}/files/{kind}/{index}', MakerFileController::class)
            ->whereIn('kind', ['photo', 'consent'])->whereNumber('index')
            ->name('makers.file')->middleware('can:makers.view');
    });
