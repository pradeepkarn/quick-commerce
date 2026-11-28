<?php

namespace App\Insights;

use App\Insights\Listeners\RecordOrderPlaced;
use App\Orders\Events\OrderPlaced;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Visitor insights (docs/prompts/visitor-insights.md).
 */
class InsightsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(VisitorTracker::class, fn () => new VisitorTracker);
    }

    public function boot(): void
    {
        Event::listen(OrderPlaced::class, RecordOrderPlaced::class);
    }
}
