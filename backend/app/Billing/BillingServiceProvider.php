<?php

namespace App\Billing;

use App\Billing\Console\StartTrialsCommand;
use App\Billing\Services\BillingService;
use App\Billing\Services\PlanLimits;
use Illuminate\Support\ServiceProvider;

/**
 * Merchant plans, trials and limits (docs/prompts/saas-billing.md). Plans and settings are edited in admin.
 */
class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(BillingService::class);
        $this->app->singleton(PlanLimits::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([StartTrialsCommand::class]);
        }
    }
}
