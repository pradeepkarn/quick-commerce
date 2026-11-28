<?php

namespace App\Http\Middleware;

use App\Catalog\Support\CategoryLandings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "/products?vertical=table-lamps" moved to "/table-lamps" (CategoryLandings). Only the plain link moves; with any
 * other filter, search or page in it, the list is shown as before.
 */
class RedirectToCategoryLanding
{
    public function handle(Request $request, Closure $next): Response
    {
        $query = $request->query();
        $vertical = $query['vertical'] ?? null;

        if ($request->isMethod('GET') && count($query) === 1 && is_string($vertical) && CategoryLandings::for($vertical) !== null) {
            return redirect()->to(CategoryLandings::verticalUrl($vertical), 301);
        }

        return $next($request);
    }
}
