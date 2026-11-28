<?php

namespace App\CatalogImport;

use App\CatalogImport\Console\RollbackCatalogImportCommand;
use App\CatalogImport\Console\RunCatalogImportCommand;
use Illuminate\Support\ServiceProvider;

/**
 * Imports catalogs from other sites. Each site has a mapping in config/catalog_import/{name}.php naming its
 * CatalogSource class; the importer, run log and rollback are shared.
 */
class CatalogImportServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([RunCatalogImportCommand::class, RollbackCatalogImportCommand::class]);
        }
    }
}
