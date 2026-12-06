<?php

use App\Exports\Http\Controllers\ExportDownloadController;
use App\Http\Controllers\FeeInvoiceController;
use App\Http\Controllers\SellerDocumentController;
use App\Http\Controllers\SellerStoreSelectController;
use App\Http\Controllers\SubscriptionInvoiceController;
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
        // The owner's plan and usage (docs/prompts/saas-billing.md); open to suspended merchants too
        Route::livewire('billing', 'pages::seller.billing')->name('billing');
        Route::get('billing/invoices/{invoice}', [SubscriptionInvoiceController::class, 'seller'])->name('billing.invoices.show');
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

    // Any account with a store to work in (owner or staff): pick the store, then the order queue
    Route::prefix('seller')->name('seller.')->group(function () {
        Route::livewire('stores/choose', 'pages::seller.stores-choose')->name('stores.choose');
        Route::post('stores/{storeId}/select', SellerStoreSelectController::class)->name('stores.select');
        Route::livewire('orders', 'pages::seller.orders-index')->middleware('seller.web:view_orders')->name('orders.index');
    });

    // Catalogue and stock of the selected store: owners and managers
    Route::middleware(['seller.web:manage_catalog'])->prefix('seller')->name('seller.')->group(function () {
        Route::livewire('products', 'pages::seller.products-index')->name('products.index');
        Route::livewire('products/create', 'pages::seller.products-create')->name('products.create');
        Route::livewire('products/{product}/edit', 'pages::seller.products-edit')->name('products.edit');
    });

    // Merchant-level pages: the approved owner (Overview, Stores and staff, Merchant Profile, Settings)
    Route::middleware(['ensure.seller'])->prefix('seller')->name('seller.')->group(function () {
        Route::livewire('/', 'pages::seller.dashboard')->name('dashboard');
        Route::livewire('stores', 'pages::seller.stores-index')->name('stores.index');
        Route::livewire('stores/create', 'pages::seller.store-settings')->name('stores.create');
        Route::livewire('stores/{storeId}', 'pages::seller.store-settings')->name('stores.edit');
        Route::livewire('stores/{storeId}/staff', 'pages::seller.store-staff')->name('stores.staff');
        Route::livewire('riders', 'pages::seller.riders')->name('riders');
        Route::livewire('profile', 'pages::seller.profile')->name('profile');
        Route::livewire('settings', 'pages::seller.settings')->name('settings');
    });
});
