<?php

namespace App\Exports\Jobs;

use App\Exports\DTOs\ExportScope;
use App\Exports\Enums\ExportStatus;
use App\Exports\Exceptions\TooManyRows;
use App\Exports\Models\Export;
use App\Exports\Policies\ExportPolicy;
use App\Exports\Services\ReportRegistry;
use App\Exports\Support\CsvWriter;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Builds one export file. Runs once: a failed export is retried by the seller, as a new export.
 */
class GenerateExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public string $exportId,
    ) {}

    public function handle(ReportRegistry $reports, ExportPolicy $policy): void
    {
        $export = Export::find($this->exportId);

        // Only a queued export is built: a duplicate job or a pruned row does nothing
        if (! $export || $export->status !== ExportStatus::Queued) {
            return;
        }

        if ($export->requested_by_type === Export::REQUESTED_BY_USER
            && ! $policy->download(User::find($export->requested_by_id), $export)) {
            $this->markFailed($export, 'This account no longer has access to the report.');

            return;
        }

        $export->update(['status' => ExportStatus::Running, 'started_at' => now()]);

        $stream = null;

        try {
            // The seller limit comes from the stored row, never from the job's arguments
            $scope = $export->seller_profile_id !== null
                ? ExportScope::forSeller($export->seller_profile_id)
                : ExportScope::allSellers();

            $report = $reports->get($export->report);
            $writer = new CsvWriter($report->headings());
            $maxRows = (int) config('exports.max_rows', 200_000);

            foreach ($report->rows($scope, $export->exportFilters()) as $row) {
                if ($writer->rowCount() >= $maxRows) {
                    throw new TooManyRows;
                }

                $writer->add($row);
            }

            $stream = $writer->stream();
            $path = $this->path($export);
            Storage::disk($this->disk())->writeStream($path, $stream);

            $export->update([
                'status' => ExportStatus::Ready,
                'row_count' => $writer->rowCount(),
                'file_path' => $path,
                'file_size' => Storage::disk($this->disk())->size($path),
                'finished_at' => now(),
                'expires_at' => now()->addDays((int) config('exports.retention_days', 30)),
            ]);
        } catch (TooManyRows) {
            $this->markFailed($export, 'Too many rows. Choose a shorter date range.');
        } catch (Throwable $e) {
            report($e);
            $this->markFailed($export, 'Something went wrong while building this report. Please try again.');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function markFailed(Export $export, string $message): void
    {
        $export->update(['status' => ExportStatus::Failed, 'error' => $message, 'finished_at' => now()]);
    }

    private function path(Export $export): string
    {
        return sprintf('exports/%s/%s.csv', $export->seller_profile_id ?? 'all', $export->id);
    }

    private function disk(): string
    {
        return (string) config('exports.disk', 'local');
    }
}
