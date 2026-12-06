<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Stores\Access\SellerAccessResolver;
use App\Stores\Enums\StorePermission;
use App\Stores\Tenancy\MerchantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Seller API: the resolved role must allow the action (403), and staff must have picked a store first (422). */
class EnsureSellerPermission
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $access = MerchantContext::access($request);
        if ($access === null || $access->role === null) {
            // Applicants and accounts with no store left can sign in, but have no store work at all
            $user = $request->user();
            if (! $user instanceof User || ! app(SellerAccessResolver::class)->admissible($user)) {
                return response()->json(['error' => ['code' => 'forbidden', 'message' => 'Your seller account has no store to work in yet.']], 403);
            }

            return response()->json(['error' => [
                'code' => 'validation_failed', 'message' => 'Select one of your stores.',
                'fields' => ['X-Store-Id' => ['Select one of your active stores.']],
            ]], 422);
        }

        if (! $access->can(StorePermission::from($permission))) {
            $message = $access->role->can(StorePermission::from($permission)) && ! $access->isServing()
                ? 'Selling is paused because the plan is unpaid. The owner can pay on the website to switch it back on.'
                : 'Your role in this store does not allow this.';

            return response()->json(['error' => ['code' => 'forbidden', 'message' => $message]], 403);
        }

        return $next($request);
    }
}
