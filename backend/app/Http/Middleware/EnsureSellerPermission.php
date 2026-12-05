<?php

namespace App\Http\Middleware;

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
            return response()->json(['error' => [
                'code' => 'validation_failed', 'message' => 'Select one of your stores.',
                'fields' => ['X-Store-Id' => ['Select one of your active stores.']],
            ]], 422);
        }

        if (! $access->can(StorePermission::from($permission))) {
            return response()->json(['error' => ['code' => 'forbidden', 'message' => 'Your role in this store does not allow this.']], 403);
        }

        return $next($request);
    }
}
