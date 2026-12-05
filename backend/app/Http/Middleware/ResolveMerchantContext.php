<?php

namespace App\Http\Middleware;

use App\Models\CustomerApiToken;
use App\Models\User;
use App\Stores\Access\SellerAccessResolver;
use App\Stores\Tenancy\MerchantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveMerchantContext
{
    public function __construct(private readonly SellerAccessResolver $resolver) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $mode = 'resolve'): Response
    {
        if ($mode === 'resolve') {
            $user = $request->user();
            if ($request->attributes->get('api_app') === CustomerApiToken::APP_SELLER && $user instanceof User) {
                $selected = $request->header('X-Store-Id');
                $access = $this->resolver->resolve($user, is_string($selected) ? $selected : null);
                MerchantContext::setAccess($request, $access);
            } elseif ($user instanceof User && $request->hasSession()) {
                MerchantContext::setAccess($request, $this->resolver->resolveForSession($user, $request->session()));
            } else {
                MerchantContext::set($request, null);
            }
        }

        try {
            return $next($request);
        } finally {
            MerchantContext::clear($request);
        }
    }
}
