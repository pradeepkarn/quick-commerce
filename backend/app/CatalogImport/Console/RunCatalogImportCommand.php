<?php

namespace App\CatalogImport\Console;

use App\CatalogImport\Models\CatalogImportRun;
use App\CatalogImport\Services\CatalogImporter;
use Illuminate\Console\Command;

class RunCatalogImportCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'catalog-import:run
        {source : Name of a mapping in config/catalog_import, e.g. originitems}
        {--apply : Import for real (without it: a dry run that changes nothing)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import a catalog from another site (dry run unless --apply)';

    /**
     * Execute the console command.
     */
    public function handle(CatalogImporter $importer): int
    {
        [$source, $mapping] = CatalogImporter::sourceFor($this->argument('source'));
        $apply = (bool) $this->option('apply');

        $this->info(($apply ? 'Importing' : 'Dry run of')." \"{$source->key()}\"…");
        $run = $importer->run($source, $mapping, $apply);

        $this->report($run);

        if ($run->status === CatalogImportRun::STATUS_FAILED) {
            $this->error("Run #{$run->id} failed: {$run->error}");

            return self::FAILURE;
        }

        $this->newLine();
        $this->line($apply
            ? "Run #{$run->id} applied. Undo it with: php artisan catalog-import:rollback {$run->id}"
            : "Run #{$run->id} was a dry run: nothing was changed. Import with: php artisan catalog-import:run {$source->key()} --apply");

        return self::SUCCESS;
    }

    protected function report(CatalogImportRun $run): void
    {
        $actions = ['created', 'updated', 'unchanged', 'skipped', 'warning', 'error'];
        $rows = [];
        foreach ($run->summary ?? [] as $type => $counts) {
            $rows[] = [$type, ...array_map(fn ($a) => $counts[$a] ?? 0, $actions)];
        }
        $this->table(['', ...$actions], $rows);

        $notes = $run->entries()->whereIn('action', ['skipped', 'warning', 'error'])->orderBy('id')->get();
        foreach ($notes->groupBy('action') as $action => $entries) {
            $this->newLine();
            $this->line(strtoupper($action).' ('.$entries->count().')');
            foreach ($entries->take(40) as $entry) {
                $this->line("  · [{$entry->external_type} {$entry->external_id}] {$entry->message}");
            }
            if ($entries->count() > 40) {
                $this->line('  … and '.($entries->count() - 40)." more (catalog_import_entries, run {$run->id})");
            }
        }
    }
}
