<?php

namespace App\Exports\Services;

use App\Exports\DTOs\ExportFilters;
use App\Exports\Enums\ExportStatus;
use App\Exports\Jobs\GenerateExport;
use App\Exports\Models\Export;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes a seller's report request: checks it, reuses an identical recent one, or queues a new file.
 */
class ExportService
{
    public function __construct(
        private ReportRegistry $reports,
    ) {}

    /**
     * @throws ValidationException keyed "report", "from" or "to"
     */
    public function requestForSeller(int $sellerProfileId, int $userId, string $report, ExportFilters $filters): Export
    {
        $this->check($report, $filters);

        $options = array_intersect_key($filters->options, $this->reports->get($report)->options());
        $filters = new ExportFilters($filters->from, $filters->to, array_filter($options));

        return DB::transaction(function () use ($sellerProfileId, $userId, $report, $filters) {
            // Lock this seller's rows so two quick clicks can't both pass the limit
            $mine = Export::query()->forSeller($sellerProfileId)->lockForUpdate();

            $existing = (clone $mine)
                ->where('report', $report)
                ->where(fn ($q) => $q
                    ->whereIn('status', ExportStatus::activeValues())
                    ->orWhere(fn ($q) => $q
                        ->where('status', ExportStatus::Ready->value)
                        ->where('created_at', '>=', now()->subMinutes((int) config('exports.reuse_minutes', 10)))))
                ->latest()
                ->get()
                ->first(fn (Export $export) => $export->exportFilters()->toArray() === $filters->toArray());

            if ($existing) {
                return $existing;
            }

            $max = (int) config('exports.max_active', 3);
            if ((clone $mine)->active()->count() >= $max) {
                throw ValidationException::withMessages([
                    'report' => "You already have {$max} reports being built. Wait for one to finish, then try again.",
                ]);
            }

            $export = Export::create([
                'seller_profile_id' => $sellerProfileId,
                'requested_by_type' => Export::REQUESTED_BY_USER,
                'requested_by_id' => $userId,
                'report' => $report,
                'filters' => $filters->toArray(),
                'status' => ExportStatus::Queued,
            ]);

            GenerateExport::dispatch($export->id)->afterCommit();

            return $export;
        });
    }

    /**
     * @throws ValidationException
     */
    private function check(string $report, ExportFilters $filters): void
    {
        if (! $this->reports->has($report)) {
            throw ValidationException::withMessages(['report' => 'Choose a report.']);
        }

        if ($filters->to->lt($filters->from)) {
            throw ValidationException::withMessages(['to' => 'The end date must be on or after the start date.']);
        }

        $today = now(ExportFilters::timezone())->startOfDay();
        if ($filters->from->gt($today)) {
            throw ValidationException::withMessages(['from' => 'The start date can\'t be in the future.']);
        }

        $maxDays = (int) config('exports.max_days', 366);
        if ($filters->from->diffInDays($filters->to) + 1 > $maxDays) {
            throw ValidationException::withMessages(['to' => "Choose a range of {$maxDays} days or less."]);
        }
    }
}
