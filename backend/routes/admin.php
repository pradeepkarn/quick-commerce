<?php

use App\Content\Http\Controllers\PageExportController;
use App\Content\Models\ContentPage;
use App\Content\Models\ContentPageVersion;
use App\Content\Services\PageResolver;
use App\Enquiries\Http\EnquiryFileController;
use App\Helpdesk\Http\Controllers\TicketAttachmentController;
use App\Http\Controllers\Admin\AdminSellerDocumentController;
use App\Http\Controllers\Admin\SupportSessionController;
use App\Http\Controllers\FeeInvoiceController;
use App\Http\Middleware\AuthenticateAdminSession;
use App\Http\Middleware\EnsureAdminIsActive;
use App\Http\Middleware\EnsureAdminPasswordChanged;
use App\Returns\Http\Controllers\ReturnPhotoController;
use App\Returns\Http\Controllers\RtoPhotoController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::middleware('guest:admin')->group(function () {
    Route::livewire('login', 'pages::admin.login')->name('login');
    Route::livewire('set-password/{token}', 'pages::admin.auth.set-password')->name('password.set');
});

Route::middleware(['auth:admin', EnsureAdminIsActive::class, AuthenticateAdminSession::class, EnsureAdminPasswordChanged::class])->group(function () {
    Route::livewire('/', 'pages::admin.dashboard')->name('dashboard');
    Route::livewire('force-change-password', 'pages::admin.auth.force-change-password')->name('password.force-change');

    // Support sign-in: a Super Admin signs in as a customer, seller or artisan who allowed it (docs/prompts/support-sign-in.md)
    Route::post('support-session/{type}/{id}', [SupportSessionController::class, 'start'])
        ->whereIn('type', ['user', 'maker'])->whereNumber('id')->name('support-session.start');
    Route::post('support-session/{type}/{id}/allow', [SupportSessionController::class, 'allow'])
        ->whereIn('type', ['user', 'maker'])->whereNumber('id')->name('support-session.allow');

    // Customers
    Route::livewire('customers', 'pages::admin.customers')->name('customers')->middleware('can:customers.view');
    Route::livewire('customers/{user}', 'pages::admin.customer-details')->name('customers.show')->middleware('can:customers.view');

    // Sellers & KYC
    Route::livewire('sellers', 'pages::admin.sellers-index')->name('sellers.index')->middleware('can:sellers.view');
    Route::livewire('sellers/{sellerProfile}', 'pages::admin.sellers-show')->name('sellers.show')->middleware('can:sellers.view');
    Route::livewire('sellers/{sellerProfile}/pickup', 'pages::admin.seller-pickup')->name('sellers.pickup')->middleware('can:shipping.view');
    Route::get('sellers/documents/{document}', [AdminSellerDocumentController::class, 'show'])->name('sellers.documents.show')->middleware('can:sellers.kyc');

    // Catalog & Brands
    Route::livewire('catalog/categories', 'pages::admin.catalog.categories')->name('catalog.categories')->middleware('can:catalog.categories');
    Route::livewire('catalog/verticals', 'pages::admin.catalog.verticals')->name('catalog.verticals')->middleware('can:catalog.verticals');
    Route::livewire('catalog/verticals/{vertical}/attributes', 'pages::admin.catalog.vertical-attributes')->name('catalog.vertical-attributes')->middleware('can:catalog.attributes');
    Route::livewire('catalog/brands', 'pages::admin.catalog.brands')->name('catalog.brands')->middleware('can:catalog.brands.manage');
    Route::livewire('catalog/products', 'pages::admin.catalog.products')->name('catalog.products')->middleware('can:catalog.products.view');
    Route::livewire('catalog/products/videos', 'pages::admin.catalog.video-engagement')->name('catalog.products.videos')->middleware('can:catalog.qc');

    // Reviews & Moderation
    Route::livewire('reviews', 'pages::admin.reviews-index')->name('reviews.index')->middleware('can:reviews.view');

    // Orders
    Route::livewire('orders', 'pages::admin.orders-index')->name('orders.index')->middleware('can:orders.view');
    Route::livewire('orders/{order}', 'pages::admin.orders-show')->name('orders.show')->middleware('can:orders.view');

    // Fees & Commissions
    Route::livewire('fees', 'pages::admin.fees-index')->name('fees.index')->middleware('can:fees.view');
    Route::livewire('fees/settlement-preview', 'pages::admin.settlement-preview')->name('fees.settlement-preview')->middleware('can:fees.view');
    Route::livewire('fees/shipping-rate', 'pages::admin.shipping-rate')->name('fees.shipping-rate')->middleware('can:fees.view');
    Route::livewire('fees/create', 'pages::admin.fees-edit')->name('fees.create')->middleware('can:fees.manage');
    Route::livewire('fees/{feeSchedule}', 'pages::admin.fees-show')->name('fees.show')->middleware('can:fees.view');
    Route::livewire('fees/{feeSchedule}/edit', 'pages::admin.fees-edit')->name('fees.edit')->middleware('can:fees.manage');

    // Payments
    Route::livewire('payments', 'pages::admin.payments-index')->name('payments.index')->middleware('can:payments.view');
    Route::livewire('payments/settings', 'pages::admin.payment-settings')->name('payments.settings')->middleware('can:payments.manage');

    // Settlements & Payouts
    Route::livewire('settlements', 'pages::admin.settlements-index')->name('settlements.index')->middleware('can:settlements.view');
    Route::livewire('settlements/reports', 'pages::admin.settlements-reports')->name('settlements.reports')->middleware('can:settlements.view');
    Route::livewire('settlements/fee-invoices', 'pages::admin.fee-invoices')->name('fee-invoices.index')->middleware('can:settlements.view');
    Route::get('settlements/fee-invoices/{invoice}', [FeeInvoiceController::class, 'admin'])->name('fee-invoices.show')->middleware('can:settlements.view');
    Route::livewire('payouts', 'pages::admin.payouts-index')->name('payouts.index')->middleware('can:payouts.view');

    // Shipping & Shipments
    Route::livewire('shipping/settings', 'pages::admin.shipping-settings')->name('shipping.settings')->middleware('can:shipping.view');
    Route::livewire('shipping/delivery-charges', 'pages::admin.delivery-charges')->name('shipping.delivery-charges')->middleware('can:shipping.view');
    Route::livewire('shipping/shipments', 'pages::admin.shipments-index')->name('shipments.index')->middleware('can:shipping.view');
    Route::livewire('shipping/shipments/{shipment}', 'pages::admin.shipments-show')->name('shipments.show')->middleware('can:shipping.view');

    // Returns & Claims
    Route::livewire('returns', 'pages::admin.returns-index')->name('returns.index')->middleware('can:returns.view');
    Route::get('returns/requests/{request}/photos/{kind}/{index}', [ReturnPhotoController::class, 'admin'])->whereIn('kind', ['customer', 'seller'])->whereNumber('index')->name('returns.request-photo')->middleware('can:returns.view');
    Route::livewire('refunds', 'pages::admin.refunds-index')->name('refunds.index')->middleware('can:returns.view');
    Route::get('returns/rto-reports/{report}/photos/{index}', [RtoPhotoController::class, 'admin'])->whereNumber('index')->name('returns.rto-photo')->middleware('can:returns.view');

    // Customer Support
    Route::livewire('support', 'pages::admin.support-index')->name('support.index')->middleware('can:support.view');
    // Fixed paths before support/{ticket} so they are not read as ticket numbers
    Route::livewire('support/enquiries', 'pages::admin.enquiries')->name('enquiries.index')->middleware('can:support.view');
    Route::livewire('support/enquiries/{enquiry}', 'pages::admin.enquiry-show')->name('enquiries.show')->middleware('can:support.view');
    Route::get('support/enquiries/{enquiry}/files/{index}', EnquiryFileController::class)->whereNumber('index')->name('enquiries.file')->middleware('can:support.view');
    Route::livewire('support/settings', 'pages::admin.support-settings')->name('support.settings')->middleware('can:support.settings');
    Route::livewire('support/report', 'pages::admin.support-report')->name('support.report')->middleware('can:support.view');
    Route::livewire('support/{ticket}', 'pages::admin.support-show')->name('support.show')->middleware('can:support.view');
    Route::get('support/{ticket}/messages/{message}/attachments/{index}', [TicketAttachmentController::class, 'admin'])->whereNumber(['message', 'index'])->name('support.attachment')->middleware('can:support.view');

    // Staff & Roles Management
    Route::livewire('staff', 'pages::admin.staff')->name('staff')->middleware('can:admins.view');
    Route::livewire('roles', 'pages::admin.roles')->name('roles')->middleware('can:roles.manage');
    Route::livewire('activity-logs', 'pages::admin.activity-logs')->name('activity-logs')->middleware('can:audit.view');

    // Branding & Settings
    Route::livewire('settings/branding', 'pages::admin.settings.branding')->name('settings.branding')->middleware('can:branding.view');
    Route::livewire('settings/email', 'pages::admin.settings.email')->name('settings.email')->middleware('can:branding.view');
    Route::livewire('seo', 'pages::admin.seo.settings')->name('seo.settings')->middleware('can:seo.view');
    Route::livewire('seo/redirects', 'pages::admin.seo.redirects')->name('seo.redirects')->middleware('can:seo.view');

    // Marketing email with Brevo (docs/prompts/brevo.md)
    Route::livewire('marketing/email', 'pages::admin.marketing.email')->name('marketing.email')->middleware('can:marketing.view');

    // Visitor insights (docs/prompts/visitor-insights.md)
    Route::livewire('insights', 'pages::admin.insights.dashboard')->name('insights.dashboard')->middleware('can:insights.view');
    Route::livewire('insights/settings', 'pages::admin.insights.settings')->name('insights.settings')->middleware('can:insights.view');
    Route::livewire('insights/visitors/{visitor}', 'pages::admin.insights.visitor')->name('insights.visitor')->middleware('can:insights.view');
    Route::livewire('insights/segments', 'pages::admin.insights.segments')->name('insights.segments')->middleware('can:insights.view');

    // Blog (docs/prompts/blog.md)
    Route::livewire('blog', 'pages::admin.blog.posts-index')->name('blog.index')->middleware('can:blog.view');
    Route::livewire('blog/create', 'pages::admin.blog.post-editor')->name('blog.create')->middleware('can:blog.manage');
    Route::livewire('blog/tags', 'pages::admin.blog.tags')->name('blog.tags')->middleware('can:blog.view');
    Route::livewire('blog/ai', 'pages::admin.blog.ai-draft')->name('blog.ai')->middleware(['can:blog.ai', 'can:blog.manage']);
    Route::livewire('blog/{post}/edit', 'pages::admin.blog.post-editor')->name('blog.edit')->middleware('can:blog.manage');

    // Content & Pages
    Route::livewire('pages', 'pages::admin.content.pages-index')->name('pages.index')->middleware('can:pages.view');
    Route::livewire('pages/{page}/builder', 'pages::admin.content.page-builder')->name('pages.builder')->middleware('can:pages.manage');
    Route::livewire('pages/personalised-lamps', 'pages::admin.content.personalised-page')->name('pages.personalised')->middleware('can:pages.manage');
    Route::get('pages/{page}/export', [PageExportController::class, 'export'])->name('pages.export')->middleware('can:pages.manage');
    Route::get('pages/{page}/preview', function (ContentPage $page, Request $request, PageResolver $resolver) {
        if (! $request->hasValidSignature()) {
            abort(403, 'Invalid or expired preview signature.');
        }

        $resolvedPage = null;
        if ($request->filled('version')) {
            $version = ContentPageVersion::where('page_id', $page->id)->where('id', $request->query('version'))->first();
            if ($version) {
                $resolvedPage = $resolver->resolveFromSnapshot($version->snapshot, 'preview');
            }
        }

        if (! $resolvedPage) {
            $resolvedPage = $resolver->resolve($page, 'preview');
        }

        return response()->view('pages.admin.content.preview', [
            'page' => $page,
            'resolvedPage' => $resolvedPage,
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    })->name('pages.preview')->middleware('can:pages.view');

    // Coupons & Promotions
    Route::livewire('coupons', 'pages::admin.coupons.index')->name('coupons.index')->middleware('can:coupons.view');
    Route::livewire('coupons/create', 'pages::admin.coupons.create')->name('coupons.create')->middleware('can:coupons.manage');
    Route::livewire('coupons/{coupon}/edit', 'pages::admin.coupons.edit')->name('coupons.edit')->middleware('can:coupons.manage');

    Route::livewire('profile', 'pages::admin.profile')->name('profile');

    Route::post('logout', function (Request $request) {
        Auth::guard('admin')->logout();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    })->name('logout');
});
