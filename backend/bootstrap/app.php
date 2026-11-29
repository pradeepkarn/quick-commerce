<?php

use App\Http\Middleware\AddRobotsHeader;
use App\Http\Middleware\AuthenticateAdminSession;
use App\Http\Middleware\CheckSupportSession;
use App\Http\Middleware\EnsureSellerCanFulfillOrders;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureUserIsApprovedSeller;
use App\Http\Middleware\EnsureUserPasswordChanged;
use App\Http\Middleware\ResolveCustomerApiToken;
use App\Insights\Http\RecordVisit;
use App\Orders\Models\Order;
use App\Orders\Models\SellerOrder;
use App\SEO\Redirects\RedirectResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('web')
                ->prefix((string) config('admin.path', 'admin'))
                ->name('admin.')
                ->group(base_path('routes/admin.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            AuthenticateSession::class,
            EnsureUserIsActive::class,
            EnsureUserPasswordChanged::class,
            AuthenticateAdminSession::class,
            CheckSupportSession::class,
            AddRobotsHeader::class,
            RecordVisit::class,
        ]);
        $middleware->alias([
            'ensure.seller' => EnsureUserIsApprovedSeller::class,
            'ensure.seller.orders' => EnsureSellerCanFulfillOrders::class,
            'customer.api.token' => ResolveCustomerApiToken::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'webhooks/shipping/*',
            'webhooks/payments/*',
            'webhooks/brevo/*',
        ]);

        $middleware->redirectGuestsTo(function (Request $request) {
            if ($request->routeIs('admin.*') || str_contains((string) $request->header('referer'), '/admin') || $request->is('admin/*') || $request->is('admin')) {
                return route('admin.login');
            }

            return route('login');
        });

        $middleware->redirectUsersTo(function (Request $request) {
            if ($request->routeIs('admin.*')) {
                return route('admin.dashboard');
            }

            return route('dashboard');
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // An order that was deleted, or hidden by admin as a test or archived order: "Order not available"
        // (docs/prompts/order-admin-actions.md), for pages, not for JSON or Livewire calls
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
                return null;
            }
            $missing = $e->getPrevious();
            $orderModel = $missing instanceof ModelNotFoundException
                && in_array($missing->getModel(), [Order::class, SellerOrder::class], true);
            $orderPage = $request->routeIs('orders.show', 'orders.success', 'orders.pay', 'orders.invoice', 'orders.credit-note', 'seller.orders.show', 'seller.orders.credit-notes.show');
            if ($orderModel || $orderPage) {
                return response()->view('errors.order-unavailable', [], 404);
            }

            return null;
        });

        // Old addresses go to their new page instead of a 404; the rest are logged (docs/prompts/redirects.md)
        $exceptions->render(fn (NotFoundHttpException $e, Request $request) => app(RedirectResolver::class)->handle($request));
    })->create();
