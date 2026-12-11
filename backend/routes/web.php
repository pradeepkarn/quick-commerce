<?php

use App\Http\Controllers\Admin\SupportSessionController;
use App\Http\Controllers\AppInvoiceController;
use App\Http\Controllers\RobotsController;
use App\Http\Controllers\SellerApplyHandoffController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The public web is the landing page and the legal pages: customers shop in the app (docs/prompts/cleanup-and-saas.md, D2)
Route::get('robots.txt', RobotsController::class)->name('robots');

Route::livewire('/', 'pages::storefront.home-page')->name('home');

Route::livewire('pages/{slug}', 'pages::storefront.static-page')->name('content.page');
Route::livewire('grievance-officer', 'pages::storefront.grievance-officer')->name('grievance-officer');
// Support sign-in: the bar's "End session" (docs/prompts/support-sign-in.md)
Route::post('support-session/end', [SupportSessionController::class, 'end'])->name('support-session.end');

// An app order's GST invoice, through the signed link the app gets from the orders API
Route::get('invoices/{invoice}', AppInvoiceController::class)->middleware(['signed', 'throttle:60,1'])->name('app-invoices.show');

Route::livewire('welcome/{token}', 'pages::auth.welcome')->name('welcome');

// "Sell on WaahShop" in the customer app: a one-time link that signs in as the same account and opens the application
Route::get('seller/start/{token}', SellerApplyHandoffController::class)
    ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:30,1')->name('seller.apply.handoff');

// Sign in or sign up with a mobile number and OTP (hidden on production until an SMS provider is set)
Route::livewire('login/mobile', 'pages::auth.phone-login')->name('login.phone')->middleware(['guest', 'throttle:60,1']);

Route::livewire('force-change-password', 'pages::auth.force-change-password')
    ->name('password.force-change')
    ->middleware('auth');

// After signing in on the web: sellers go to their panel, everyone else applies to sell (customers use the app)
Route::get('dashboard', function (Request $request) {
    $user = $request->user();

    return redirect()->route($user instanceof User && $user->sellerProfile ? 'seller.dashboard' : 'seller.apply');
})->middleware(['auth', 'verified'])->name('dashboard');

require __DIR__.'/settings.php';
require __DIR__.'/seller.php';
