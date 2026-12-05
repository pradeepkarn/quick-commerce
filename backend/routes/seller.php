<?php

use App\Exports\Http\Controllers\ExportDownloadController;
use App\Http\Controllers\FeeInvoiceController;
use App\Http\Controllers\SellerDocumentController;
use App\Http\Middleware\ResolveMerchantContext;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', ResolveMerchantContext::class])->group(function () {
    Route::livewire('seller/apply', 'pages::seller.onboarding')->name('seller.apply');
    Route::get('seller/documents/{document}', [SellerDocumentController::class, 'show'])->name('seller.documents.show');

    // Fee Calculator: teaser accessible to any logged-in, verified account (with or without a seller profile)
    Route::prefix('seller')->name('seller.')->group(function () {
        Route::livewire('fees/calculator', 'pages::seller.fee-calculator')->name('fees.calculator');
    });

    // Orders & Payments: accessible to approved sellers AND suspended sellers (to fulfill orders and view payouts)
    Route::middleware(['ensure.seller.orders'])->prefix('seller')->name('seller.')->group(function () {
        Route::livewire('payments', 'pages::seller.payments-index')->name('payments.index');
        Route::livewire('payments/statement', 'pages::seller.payments-statement')->name('payments.statement');
        Route::get('payments/fee-invoices/{invoice}', [FeeInvoiceController::class, 'seller'])->name('fee-invoices.show');

        // Reports stay open to suspended sellers, who still need their payment and tax records
        Route::livewire('reports', 'pages::seller.reports-index')->name('reports.index');
        Route::get('reports/{export}/download', ExportDownloadController::class)->name('reports.download');

        // Support stays open to suspended sellers, who often need it most
        Route::livewire('support', 'pages::seller.support-index')->name('support.index');
        Route::livewire('support/new', 'pages::seller.support-create')->name('support.create');
        Route::livewire('support/{ticket}', 'pages::seller.support-show')->name('support.show');
    });

    // Store operations requiring active approval (Overview, Products, Store Profile, Settings)
    Route::middleware(['ensure.seller'])->prefix('seller')->name('seller.')->group(function () {
        Route::livewire('/', 'pages::seller.dashboard')->name('dashboard');
        Route::livewire('stores', 'pages::seller.stores-index')->name('stores.index');
        Route::livewire('stores/create', 'pages::seller.store-settings')->name('stores.create');
        Route::livewire('stores/{storeId}', 'pages::seller.store-settings')->name('stores.edit');
        Route::livewire('products', 'pages::seller.products-index')->name('products.index');
        Route::livewire('products/create', 'pages::seller.products-create')->name('products.create');
        Route::livewire('products/{product}/edit', 'pages::seller.products-edit')->name('products.edit');
        Route::livewire('profile', 'pages::seller.profile')->name('profile');
        Route::livewire('settings', 'pages::seller.settings')->name('settings');
    });
});
