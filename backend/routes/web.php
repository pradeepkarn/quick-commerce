<?php

use App\Catalog\Support\CategoryLandings;
use App\Checkout\Services\CheckoutIntentService;
use App\Helpdesk\Http\Controllers\TicketAttachmentController;
use App\Http\Controllers\Admin\SupportSessionController;
use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Controllers\GoogleShoppingFeedController;
use App\Http\Controllers\LlmsTxtController;
use App\Http\Controllers\RobotsController;
use App\Http\Controllers\SitemapController;
use App\Http\Middleware\RedirectToCategoryLanding;
use App\Insights\Http\ConsentController;
use App\Marketing\Http\NewsletterController;
use App\Models\User;
use App\Orders\Http\Controllers\TaxDocumentController;
use App\Personalisation\PersonalisationPhotoController;
use App\Wishlist\Http\WishlistController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('robots.txt', RobotsController::class)->name('robots');
// A short guide to the shop for AI search tools (llmstxt.org)
Route::get('llms.txt', LlmsTxtController::class)->name('llms');
// Product feed for Google Merchant Center (free Shopping listings)
Route::get('feeds/google-shopping.xml', GoogleShoppingFeedController::class)->name('feeds.google-shopping');
Route::get('sitemap.xml', [SitemapController::class, 'index'])->name('sitemap.index');
Route::get('sitemap-pages.xml', [SitemapController::class, 'pages'])->name('sitemap.pages');
Route::get('sitemap-categories.xml', [SitemapController::class, 'categories'])->name('sitemap.categories');
Route::get('sitemap-sellers.xml', [SitemapController::class, 'sellers'])->name('sitemap.sellers');
Route::get('sitemap-blog.xml', [SitemapController::class, 'blog'])->name('sitemap.blog');
Route::get('sitemap-products-{chunk}.xml', [SitemapController::class, 'products'])
    ->whereNumber('chunk')
    ->name('sitemap.products');

Route::livewire('/', 'pages::storefront.home-page')->name('home');
// A shared reel (docs/prompts/product-videos.md, V3b): the home page with that video open and its own link preview
Route::livewire('/watch/{reel}', 'pages::storefront.home-page')->whereNumber('reel')->name('reels.watch');

// Cookie banner choice (docs/prompts/visitor-insights.md)
Route::post('cookie-choices', ConsentController::class)->middleware('throttle:20,1')->name('insights.consent');

// Wishlist (docs/prompts/wishlist-share.md): guests keep theirs in the session, signed-in customers in the database
Route::livewire('wishlist', 'pages::storefront.wishlist')->name('wishlist');
Route::post('wishlist/{product}', [WishlistController::class, 'toggle'])->whereNumber('product')->middleware('throttle:60,1')->name('wishlist.toggle');
Route::livewire('pages/{slug}', 'pages::storefront.static-page')->name('content.page');
Route::livewire('blog', 'pages::storefront.blog-index')->name('blog.index');
Route::livewire('blog/tag/{slug}', 'pages::storefront.blog-tag')->name('blog.tag');
Route::livewire('blog/{slug}', 'pages::storefront.blog-show')->name('blog.show');
Route::livewire('grievance-officer', 'pages::storefront.grievance-officer')->name('grievance-officer');
// Sell on Khilauna: what selling here is like, then the application (seller.apply)
Route::livewire('sell', 'pages::storefront.sell')->name('sell');
// How personalised LED acrylic lamps work, and the designs on sale (a story page)
Route::livewire('personalised-led-lamps', 'pages::storefront.personalised-lamps')->name('personalised-lamps');
// Offers by email: footer sign-up with a confirm link, and Brevo's unsubscribe webhook (docs/prompts/brevo.md)
Route::post('newsletter', [NewsletterController::class, 'subscribe'])->name('newsletter.subscribe')->middleware('throttle:5,10');
// Support sign-in: the bar's "End session" (docs/prompts/support-sign-in.md)
Route::post('support-session/end', [SupportSessionController::class, 'end'])->name('support-session.end');
Route::get('newsletter/confirm/{token}', [NewsletterController::class, 'confirm'])->name('newsletter.confirm')->middleware('throttle:20,1');
Route::post('webhooks/brevo/{secret}', [NewsletterController::class, 'brevoWebhook'])->name('webhooks.brevo')->middleware('throttle:120,1');

// Bulk and corporate enquiries (docs/prompts/bulk-orders.md)
Route::livewire('bulk-orders', 'pages::storefront.bulk-orders')->name('bulk-orders');
Route::livewire('sellers/{slug}', 'pages::storefront.seller-show')->name('sellers.show');

Route::livewire('products', 'pages::storefront.product-index')->name('products.index')->middleware(RedirectToCategoryLanding::class);
// Landing pages for product types ("/table-lamps"): the same list, with its type chosen (CategoryLandings)
foreach (CategoryLandings::LANDINGS as $landingSlug => $landingPage) {
    Route::livewire($landingPage['path'], 'pages::storefront.product-index')
        ->defaults('landing', $landingSlug)
        ->name(CategoryLandings::routeName($landingSlug));
}
Route::livewire('{slug}/p/{upid}', 'pages::storefront.product-show')->name('product.show');

Route::livewire('cart', 'pages::storefront.cart')->name('cart');

// A customer's personalisation photo, through signed links on order and cart pages
Route::get('personalisation/photo', PersonalisationPhotoController::class)->name('personalisation.photo');

Route::get('checkout/resume-buy-now', function (Request $request, CheckoutIntentService $checkoutService) {
    $listingId = $request->session()->pull('pending_buy_now_listing_id');
    $personalisation = $request->session()->pull('pending_buy_now_personalisation');
    if (! $listingId) {
        return redirect()->route('cart');
    }

    $user = $request->user();
    if (! ($user instanceof User)) {
        return redirect()->route('login');
    }

    try {
        $intent = $checkoutService->createOrReuseBuyNowIntent($user, (int) $listingId, 1, is_array($personalisation) ? $personalisation : null);

        return redirect()->route('checkout.show', ['intent' => $intent->id]);
    } catch (DomainException $e) {
        return redirect()->route('cart')->with('error', $e->getMessage());
    }
})->middleware('auth')->name('checkout.resume-buy-now');

Route::livewire('checkout/{intent}', 'pages::storefront.checkout-summary')
    ->middleware('auth')
    ->name('checkout.show');

Route::middleware('auth')->group(function () {
    Route::livewire('orders', 'pages::storefront.order-index')->name('orders.index');
    Route::livewire('orders/{order}/success', 'pages::storefront.order-success')->name('orders.success');
    Route::livewire('orders/{order}/pay', 'pages::storefront.order-pay')->name('orders.pay');
    Route::livewire('orders/{order}', 'pages::storefront.order-show')->name('orders.show');
    Route::get('orders/{order}/invoices/{sellerOrder}', [TaxDocumentController::class, 'customerInvoice'])->name('orders.invoice');
    Route::get('orders/{order}/credit-notes/{creditNote}', [TaxDocumentController::class, 'customerCreditNote'])->name('orders.credit-note');
    Route::livewire('addresses', 'pages::storefront.address-index')->name('addresses.index');

    Route::livewire('support', 'pages::storefront.support-index')->name('support.index');
    Route::livewire('support/new', 'pages::storefront.support-create')->name('support.create');
    Route::livewire('support/{ticket}', 'pages::storefront.support-show')->name('support.show');
    Route::get('support/{ticket}/messages/{message}/attachments/{index}', [TicketAttachmentController::class, 'requester'])->whereNumber(['message', 'index'])->name('support.attachment');
});

Route::livewire('welcome/{token}', 'pages::auth.welcome')->name('welcome');

// Sign in or sign up with a mobile number and OTP (hidden on production until an SMS provider is set)
Route::livewire('login/mobile', 'pages::auth.phone-login')->name('login.phone')->middleware(['guest', 'throttle:60,1']);

// "Continue with Google" (off until GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET are set)
Route::middleware(['guest', 'throttle:30,1'])->group(function () {
    Route::get('auth/google/redirect', [GoogleLoginController::class, 'redirect'])->name('login.google');
    Route::get('auth/google/callback', [GoogleLoginController::class, 'callback'])->name('login.google.callback');
    // The One Tap popup on store pages posts Google's credential here
    Route::post('auth/google/one-tap', [GoogleLoginController::class, 'oneTap'])->name('login.google.one-tap');
});

Route::livewire('force-change-password', 'pages::auth.force-change-password')
    ->name('password.force-change')
    ->middleware('auth');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('dashboard', 'pages::storefront.dashboard')->name('dashboard');
});
require __DIR__.'/settings.php';
require __DIR__.'/seller.php';
