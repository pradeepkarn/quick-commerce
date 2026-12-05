<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Stores\Tenancy\MerchantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveMerchantContext
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $mode = 'resolve'): Response
    {
        if ($mode === 'resolve') {
            $user = $request->user();
            MerchantContext::set($request, $user instanceof User ? $user : null);
        }

        try {
            return $next($request);
        } finally {
            MerchantContext::clear($request);
        }
    }
}
