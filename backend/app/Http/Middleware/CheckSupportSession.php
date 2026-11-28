<?php

namespace App\Http\Middleware;

use App\Services\SupportSignIn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Support sign-in (docs/prompts/support-sign-in.md): during a Super Admin's support session, ends it once it may no
 * longer go on (consent off, idle, admin signed out) and logs each change made.
 */
class CheckSupportSession
{
    public function __construct(private readonly SupportSignIn $support) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && $request->session()->has(SupportSignIn::SESSION)) {
            $this->support->check($request);
        }

        return $next($request);
    }
}
