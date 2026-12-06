<?php

namespace App\Http\Middleware;

use App\Billing\Services\BillingAccess;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsApprovedSeller
{
    private const OPEN_WHEN_LAPSED = ['seller.dashboard', 'seller.profile', 'seller.settings', 'seller.stores.index'];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::guard('web')->check()) {
            return redirect()->route('login');
        }

        /** @var User $user */
        $user = Auth::guard('web')->user();

        if (! $user->isSeller()) {
            return redirect()->route('seller.apply');
        }

        // Plan lapsed: the overview and profile stay open; stores, staff and riders wait until the plan is paid
        $merchantId = (int) $user->sellerProfile?->id;
        if (! $request->routeIs(self::OPEN_WHEN_LAPSED) && ! app(BillingAccess::class)->isServing($merchantId)) {
            return redirect()->route('seller.billing')->with('billing_notice', 'Selling is paused because the plan is unpaid. Pay below to switch it back on.');
        }

        return $next($request);
    }
}
