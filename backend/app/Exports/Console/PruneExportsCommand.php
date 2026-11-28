<?php

namespace App\Exports\Console;

use App\Exports\Enums\ExportStatus;
use App\Exports\Models\Export;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes export files past their expiry (the rows stay, so sellers see the history), and fails exports whose
 * job was killed mid-build so they stop counting towards the seller's limit.
 */
class PruneExportsCommand extends Command
{
    protected $signature = 'exports:prune';

    protected $description = 'Delete expired export files and fail exports stuck while building';

    public function handle(): int
    {
        $disk = Storage::disk((string) config('exports.disk', 'local'));
        $expired = 0;

        Export::query()
            ->where('status', ExportStatus::Ready->value)
            ->where('expires_at', '<=', now())
            ->chunkById(200, function ($exports) use ($disk, &$expired) {
                foreach ($exports as $export) {
                    if ($export->file_path !== null) {
                        $disk->delete($export->file_path);
                    }

                    $export->update(['status' => ExportStatus::Expired, 'file_path' => null]);
                    $expired++;
                }
            });

        $stuck = Export::query()
            ->where('status', ExportStatus::Running->value)
            ->where('started_at', '<=', now()->subMinutes((int) config('exports.stuck_after_minutes', 60)))
            ->update([
                'status' => ExportStatus::Failed->value,
                'error' => 'Building this report took too long. Please try again, perhaps with a shorter date range.',
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

        $this->info("Expired {$expired} export(s); failed {$stuck} stuck export(s).");

        return self::SUCCESS;
    }
}
