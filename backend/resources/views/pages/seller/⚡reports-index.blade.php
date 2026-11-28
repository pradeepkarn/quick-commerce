<?php

use App\Exports\DTOs\ExportFilters;
use App\Exports\Models\Export;
use App\Exports\Services\ExportService;
use App\Exports\Services\ReportRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Seller report exports (docs/prompts/exports.md): request a CSV, then download it here once it is built.
 */
new #[Layout('layouts.seller')] #[Title('Reports')] class extends Component {
    use WithPagination;

    public string $report = 'settlements';

    public string $preset = 'last_month';

    public string $from = '';

    public string $to = '';

    /** @var array<string, bool> */
    public array $options = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->sellerProfile, 403);

        if (request()->filled('report') && app(ReportRegistry::class)->has((string) request()->string('report'))) {
            $this->report = (string) request()->string('report');
        }

        $this->applyPreset();
    }

    public function updatedPreset(): void
    {
        $this->applyPreset();
    }

    public function updatedReport(): void
    {
        $this->options = [];
        $this->resetErrorBag();
    }

    /**
     * Fills the dates for a preset; "custom" keeps what the seller typed.
     */
    public function applyPreset(): void
    {
        $today = CarbonImmutable::now(ExportFilters::timezone())->startOfDay();
        $financialYearStart = $today->month >= 4 ? $today->setDate($today->year, 4, 1) : $today->setDate($today->year - 1, 4, 1);

        [$from, $to] = match ($this->preset) {
            'this_month' => [$today->startOfMonth(), $today],
            'last_7_days' => [$today->subDays(6), $today],
            'last_30_days' => [$today->subDays(29), $today],
            'this_financial_year' => [$financialYearStart, $today],
            'custom' => [null, null],
            default => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
        };

        if ($from && $to) {
            $this->from = $from->toDateString();
            $this->to = $to->toDateString();
        }
    }

    public function requestReport(): void
    {
        $this->validate([
            'report' => ['required', 'string'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
        ], [], ['from' => 'start date', 'to' => 'end date']);

        $user = auth()->user();
        $filters = ExportFilters::fromArray(['from' => $this->from, 'to' => $this->to, 'options' => $this->options]);

        try {
            $export = app(ExportService::class)->requestForSeller((int) $user->sellerProfile->id, (int) $user->id, $this->report, $filters);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->resetPage();
        session()->flash('status', $export->wasRecentlyCreated
            ? 'Your report is being built. It usually takes about a minute.'
            : 'You already asked for this report, so we\'ve kept that one.');
    }

    public function retry(string $exportId): void
    {
        $export = $this->mine()->whereKey($exportId)->firstOrFail();
        $user = auth()->user();

        try {
            app(ExportService::class)->requestForSeller((int) $user->sellerProfile->id, (int) $user->id, $export->report, $export->exportFilters());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->resetPage();
    }

    /**
     * @return array<string, \App\Exports\Contracts\ExportReport>
     */
    #[Computed]
    public function reports(): array
    {
        return app(ReportRegistry::class)->all();
    }

    /**
     * @return LengthAwarePaginator<int, Export>
     */
    #[Computed]
    public function exports(): LengthAwarePaginator
    {
        return $this->mine()->latest()->paginate(20);
    }

    #[Computed]
    public function building(): bool
    {
        return $this->mine()->active()->exists();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Export>
     */
    private function mine()
    {
        return Export::query()->forSeller((int) auth()->user()->sellerProfile->id);
    }

    public function reportLabel(string $key): string
    {
        return isset($this->reports[$key]) ? $this->reports[$key]->label() : ucfirst($key);
    }

    public function fileSize(?int $bytes): string
    {
        if ($bytes === null) {
            return '';
        }

        return $bytes >= 1048576 ? number_format($bytes / 1048576, 1).' MB' : max(1, (int) ceil($bytes / 1024)).' KB';
    }
}; ?>

<div class="space-y-6" @if ($this->building) wire:poll.5s @endif>
    <div>
        <h1 class="text-xl font-black text-zinc-900 dark:text-white sm:text-2xl">Reports</h1>
        <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">
            Download your records as CSV files that open in Excel, Google Sheets or Tally. Files are kept for {{ config('exports.retention_days') }} days.
        </p>
    </div>

    @if (session('status'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-200" data-test="reports-status">
            {{ session('status') }}
        </div>
    @endif

    <!-- New report -->
    <form wire:submit="requestReport" class="space-y-5 rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <h2 class="text-sm font-bold text-zinc-900 dark:text-white">New report</h2>

        <fieldset>
            <legend class="text-xs font-semibold text-zinc-700 dark:text-zinc-300">Report</legend>
            <div class="mt-2 grid gap-3 sm:grid-cols-3">
                @foreach ($this->reports as $key => $definition)
                    <label wire:key="report-{{ $key }}" class="flex cursor-pointer gap-3 rounded-xl border p-3 transition {{ $report === $key ? 'border-emerald-500 bg-emerald-50/50 dark:border-emerald-600 dark:bg-emerald-950/20' : 'border-zinc-200 hover:bg-zinc-50 dark:border-zinc-800 dark:hover:bg-zinc-800/50' }}">
                        <input type="radio" wire:model.live="report" value="{{ $key }}" class="mt-0.5 size-4 border-zinc-300 text-emerald-600 focus:ring-emerald-500 dark:border-zinc-700 dark:bg-zinc-800" />
                        <span>
                            <span class="block text-sm font-bold text-zinc-900 dark:text-white">{{ $definition->label() }}</span>
                            <span class="mt-0.5 block text-[11px] leading-snug text-zinc-500 dark:text-zinc-400">{{ $definition->description() }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
            @error('report') <p class="mt-2 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        </fieldset>

        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <label for="report-preset" class="block text-xs font-semibold text-zinc-700 dark:text-zinc-300">Period</label>
                <select id="report-preset" wire:model.live="preset" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white">
                    <option value="last_month">Last month</option>
                    <option value="this_month">This month</option>
                    <option value="last_7_days">Last 7 days</option>
                    <option value="last_30_days">Last 30 days</option>
                    <option value="this_financial_year">This financial year</option>
                    <option value="custom">Custom dates</option>
                </select>
            </div>
            <div>
                <label for="report-from" class="block text-xs font-semibold text-zinc-700 dark:text-zinc-300">From</label>
                <input id="report-from" type="date" wire:model="from" @if ($preset !== 'custom') readonly @endif
                       class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm read-only:bg-zinc-50 read-only:text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:read-only:bg-zinc-800/50" />
                @error('from') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="report-to" class="block text-xs font-semibold text-zinc-700 dark:text-zinc-300">To</label>
                <input id="report-to" type="date" wire:model="to" @if ($preset !== 'custom') readonly @endif
                       class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm read-only:bg-zinc-50 read-only:text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:read-only:bg-zinc-800/50" />
                @error('to') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>
        </div>

        @if (isset($this->reports[$report]) && $this->reports[$report]->options() !== [])
            <div class="space-y-2">
                @foreach ($this->reports[$report]->options() as $name => $label)
                    <label wire:key="option-{{ $report }}-{{ $name }}" class="flex items-center gap-2 text-xs text-zinc-700 dark:text-zinc-300">
                        <input type="checkbox" wire:model="options.{{ $name }}" class="size-4 rounded border-zinc-300 text-emerald-600 focus:ring-emerald-500 dark:border-zinc-700 dark:bg-zinc-800" />
                        {{ $label }}
                    </label>
                @endforeach
            </div>
        @endif

        {{-- Phones: Create report stays in reach below the long list of reports --}}
        <div class="flex justify-end max-md:sticky max-md:z-20 max-md:bottom-[calc(4.5rem+env(safe-area-inset-bottom))] max-md:-mx-4 max-md:border-t max-md:border-zinc-200 max-md:bg-zinc-100/95 max-md:px-4 max-md:py-3 max-md:backdrop-blur max-md:dark:border-zinc-800 max-md:dark:bg-zinc-950/95 max-md:[&>button]:w-full max-md:[&>button]:py-3 max-md:[&>button]:text-sm">
            <button type="submit" data-test="request-report" wire:loading.attr="disabled"
                    class="rounded-xl bg-emerald-600 px-4 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700 disabled:opacity-60">
                Create report
            </button>
        </div>
    </form>

    <!-- Past reports -->
    <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <div class="border-b border-zinc-100 px-5 py-4 dark:border-zinc-800">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Your reports</h2>
        </div>

        @if ($this->exports->isEmpty())
            <p class="px-5 py-10 text-center text-xs text-zinc-500 dark:text-zinc-400">No reports yet. Create one above.</p>
        @else
            <ul class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($this->exports as $export)
                    @php($filters = $export->exportFilters())
                    <li wire:key="export-{{ $export->id }}" data-test="export-row" class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-bold text-zinc-900 dark:text-white">{{ $this->reportLabel($export->report) }}</span>
                                <span class="inline-flex rounded-full border px-2 py-0.5 text-[10px] font-bold {{ $export->status->badgeClasses() }}">{{ $export->status->label() }}</span>
                            </div>
                            <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">
                                {{ format_date($filters->from, 'd M Y') }} – {{ format_date($filters->to, 'd M Y') }}
                                &middot; requested {{ format_datetime($export->created_at) }}
                                @if ($export->status === \App\Exports\Enums\ExportStatus::Ready)
                                    &middot; {{ number_format((int) $export->row_count) }} {{ Str::plural('row', (int) $export->row_count) }}, {{ $this->fileSize($export->file_size) }}
                                    &middot; until {{ format_date($export->expires_at) }}
                                @endif
                            </p>
                            @if ($export->error)
                                <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $export->error }}</p>
                            @endif
                        </div>

                        <div class="shrink-0">
                            @if ($export->isDownloadable())
                                <a href="{{ route('seller.reports.download', $export) }}" data-test="download-export"
                                   class="inline-flex items-center gap-1.5 rounded-xl border border-zinc-200 bg-white px-3.5 py-2 text-xs font-bold text-zinc-800 shadow-xs transition hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700">
                                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/>
                                    </svg>
                                    Download
                                </a>
                            @elseif ($export->status->isActive())
                                <span class="text-xs text-zinc-500 dark:text-zinc-400">Building…</span>
                            @else
                                <button type="button" wire:click="retry('{{ $export->id }}')" data-test="retry-export"
                                        class="rounded-xl border border-zinc-200 px-3.5 py-2 text-xs font-bold text-zinc-800 transition hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">
                                    {{ $export->status === \App\Exports\Enums\ExportStatus::Expired ? 'Request again' : 'Try again' }}
                                </button>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>

            @if ($this->exports->hasPages())
                <div class="border-t border-zinc-100 px-5 py-3 dark:border-zinc-800">{{ $this->exports->links() }}</div>
            @endif
        @endif
    </div>
</div>
