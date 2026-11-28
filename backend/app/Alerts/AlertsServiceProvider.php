<?php

namespace App\Alerts;

use App\Alerts\Listeners\OrderAlertSubscriber;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The owner's order alerts by email (docs/prompts/order-alerts.md, R3).
 */
class AlertsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::subscribe(OrderAlertSubscriber::class);
    }
}
