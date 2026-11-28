<?php

namespace App\Insights\Http;

use App\Insights\VisitorTracker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records a page_view for each storefront page a visitor opens, when they allowed it (docs/prompts/visitor-insights.md).
 */
class RecordVisit
{
    public function __construct(private readonly VisitorTracker $tracker) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() === 200
            && str_contains((string) $response->headers->get('Content-Type'), 'text/html')
            && $this->tracker->isTrackablePage()
            && $this->tracker->enabled()) {
            $this->tracker->record('page_view');
        }

        return $response;
    }
}
