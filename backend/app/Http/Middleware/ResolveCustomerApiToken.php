<?php

namespace App\Http\Middleware;

use App\Models\CustomerApiToken;
use App\Services\CustomerApiTokenService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveCustomerApiToken
{
    public function handle(Request $request, Closure $next, string $mode = 'optional'): Response
    {
        $authorization = trim((string) $request->header('Authorization'));
        $token = null;

        if ($authorization !== '') {
            if (! preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) {
                return $this->unauthenticated();
            }

            $token = app(CustomerApiTokenService::class)->findValid(trim($matches[1]));
            if (! $token || ! $token->user->is_active) {
                return $this->unauthenticated();
            }

            $request->attributes->set('customer_api_token', $token);
            $request->setUserResolver(fn () => $token->user);
        }

        if ($mode === 'required' && ! ($token instanceof CustomerApiToken)) {
            return $this->unauthenticated();
        }

        return $next($request);
    }

    private function unauthenticated(): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => 'unauthenticated',
                'message' => 'Your session has ended. Please sign in again.',
            ],
        ], 401);
    }
}
