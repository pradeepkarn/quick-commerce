<?php

namespace App\Http\Middleware;

use App\SEO\SeoData;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * With indexing switched off, every response says "noindex, nofollow" in a header too, which also covers what has
 * no <head>: the sitemap, robots.txt, JSON and downloads.
 */
class AddRobotsHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! SeoData::indexingAllowed() && ! $response->headers->has('X-Robots-Tag')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }
}
