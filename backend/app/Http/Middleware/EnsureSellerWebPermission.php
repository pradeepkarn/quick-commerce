<?php

namespace App\Http\Middleware;

use App\Enums\SellerStatus;
use App\Models\User;
use App\Stores\Access\SellerAccessResolver;
use App\Stores\Enums\StorePermission;
use App\Stores\Tenancy\MerchantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seller panel pages that work in a store: the account's role there must allow the page. Staff with several stores
 * pick one first; accounts with no store at all go to the seller application.
 */
class EnsureSellerWebPermission
{
    public function __construct(private readonly SellerAccessResolver $resolver) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return redirect()->route('login');
        }

        // Livewire updates re-run this before the component restores its context, so resolve it here too
        $access = MerchantContext::access($request) ?? $this->resolver->resolveForSession($user, $request->session());
        if ($access->role === null) {
            return $this->resolver->stores($user)->isNotEmpty()
                ? redirect()->route('seller.stores.choose')
                : redirect()->route('seller.apply');
        }

        if (! $access->can(StorePermission::from($permission))) {
            // A merchant that isn't approved (suspended): the owner goes to the application status, staff to the orders
            // they may still finish; otherwise the role doesn't allow the page
            if ($access->merchant?->status !== SellerStatus::Approved) {
                return redirect()->route($access->isOwner() ? 'seller.apply' : 'seller.orders.index');
            }
            // Plan lapsed: the owner goes to pay, staff to the orders they may still finish
            if (! $access->isServing()) {
                return redirect()->route($access->isOwner() ? 'seller.billing' : 'seller.orders.index')
                    ->with('billing_notice', 'Selling is paused because the plan is unpaid.');
            }
            abort(403, 'Your role in this store does not allow this.');
        }

        return $next($request);
    }
}
