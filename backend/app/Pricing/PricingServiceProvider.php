<?php

namespace App\Pricing;

use App\Pricing\Commands\BackfillSettlementsCommand;
use App\Pricing\Commands\RefreshPricesCommand;
use Illuminate\Support\ServiceProvider;

/**
 * Settlement pricing (docs/prompts/settlement-pricing.md).
 */
class PricingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(config_path('pricing.php'), 'pricing');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([BackfillSettlementsCommand::class, RefreshPricesCommand::class]);
        }
    }
}
