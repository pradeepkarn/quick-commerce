<?php

use App\Billing\Exceptions\PlanLimitReached;
use App\Http\Middleware\AddRobotsHeader;
use App\Http\Middleware\AuthenticateAdminSession;
use App\Http\Middleware\CheckSupportSession;
use App\Http\Middleware\EnsureSellerCanFulfillOrders;
use App\Http\Middleware\EnsureSellerPermission;
use App\Http\Middleware\EnsureSellerWebPermission;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureUserIsApprovedSeller;
use App\Http\Middleware\EnsureUserPasswordChanged;
use App\Http\Middleware\ResolveCustomerApiToken;
use App\Http\Middleware\ResolveMerchantContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('api')
                ->prefix('api/v1/customer')
                ->name('api.v1.customer.')
                ->group(base_path('routes/api/customer.php'));

            Route::middleware('api')
                ->prefix('api/v1/seller')
                ->name('api.v1.seller.')
                ->group(base_path('routes/api/seller.php'));

            Route::middleware('api')
                ->prefix('api/v1/rider')
                ->name('api.v1.rider.')
                ->group(base_path('routes/api/rider.php'));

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
            ResolveMerchantContext::class.':cleanup',
        ]);
        $middleware->alias([
            'ensure.seller' => EnsureUserIsApprovedSeller::class,
            'ensure.seller.orders' => EnsureSellerCanFulfillOrders::class,
            'customer.api.token' => ResolveCustomerApiToken::class,
            'seller.can' => EnsureSellerPermission::class,
            'seller.web' => EnsureSellerWebPermission::class,
        ]);
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveMerchantContext::class);
        $middleware->prependToPriorityList(ResolveMerchantContext::class, ResolveCustomerApiToken::class);

        $middleware->validateCsrfTokens(except: [
            'webhooks/payments/*',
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
        // Over the merchant's plan: the apps show the message and offer an upgrade (web forms get a field error)
        $exceptions->render(fn (PlanLimitReached $e, Request $request) => $request->is('api/*')
            ? response()->json(['error' => ['code' => 'plan_limit', 'message' => $e->message()]], 422)
            : null);
    })->create();
