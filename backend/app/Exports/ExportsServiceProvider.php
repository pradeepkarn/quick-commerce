<?php

namespace App\Exports;

use App\Exports\Console\PruneExportsCommand;
use App\Exports\Models\Export;
use App\Exports\Policies\ExportPolicy;
use App\Exports\Services\ExportService;
use App\Exports\Services\ReportRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class ExportsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/exports.php', 'exports');

        $this->app->singleton(ReportRegistry::class);
        $this->app->singleton(ExportService::class);
    }

    public function boot(): void
    {
        Gate::policy(Export::class, ExportPolicy::class);

        if ($this->app->runningInConsole()) {
            $this->commands([PruneExportsCommand::class]);
        }
    }
}
