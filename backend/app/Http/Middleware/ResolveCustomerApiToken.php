<?php

namespace App\Http\Middleware;

use App\Models\CustomerApiToken;
use App\Services\CustomerApiTokenService;
use App\Stores\Access\SellerAccessResolver;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveCustomerApiToken
{
    public function handle(Request $request, Closure $next, string $app = CustomerApiToken::APP_CUSTOMER, string $mode = 'optional'): Response
    {
        // Which app's API this is (customer, seller or rider): a sign-in here issues that app's token
        $request->attributes->set('api_app', $app);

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

            if ($token->app !== $app) {
                return $this->forbidden("This token is for the {$token->app} app and cannot access {$app} endpoints.");
            }

            if ($app === CustomerApiToken::APP_SELLER && ! app(SellerAccessResolver::class)->admissible($token->user)) {
                return $this->forbidden('Seller access is only available for approved sellers and their store staff.');
            }

            if ($app === CustomerApiToken::APP_RIDER && ! $token->user->isRider()) {
                return $this->forbidden('Rider access is only available for active riders.');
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

    private function forbidden(string $message): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => 'forbidden',
                'message' => $message,
            ],
        ], 403);
    }
}
