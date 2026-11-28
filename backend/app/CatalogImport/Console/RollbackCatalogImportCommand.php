<?php

namespace App\CatalogImport\Console;

use App\CatalogImport\Models\CatalogImportRun;
use App\CatalogImport\Services\CatalogImporter;
use Illuminate\Console\Command;

class RollbackCatalogImportCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'catalog-import:rollback {run : Id of an applied import run} {--force : Do not ask for confirmation}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete everything an applied catalog import run created';

    /**
     * Execute the console command.
     */
    public function handle(CatalogImporter $importer): int
    {
        $run = CatalogImportRun::find($this->argument('run'));
        if (! $run) {
            $this->error("No import run #{$this->argument('run')}.");

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm("Delete everything run #{$run->id} ({$run->source}, {$run->created_at}) created?")) {
            return self::SUCCESS;
        }

        $deleted = $importer->rollback($run);
        $this->info("Run #{$run->id} rolled back: {$deleted} records deleted.");

        return self::SUCCESS;
    }
}
