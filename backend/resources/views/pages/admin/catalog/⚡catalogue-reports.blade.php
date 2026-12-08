<?php

use App\Catalog\Models\CatalogueReport;
use App\Enums\CatalogueReportStatus;
use App\Models\Admin;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/*
| "Something wrong?" (docs/prompts/catalogue-templates.md, T5): stores report wrong catalogue details. Fix the product
| on its own page, then mark the report Fixed or Not changed; the store sees the outcome and your note in the app.
*/
new #[Layout('layouts.admin')] #[Title('Catalogue reports')] class extends Component {
    use WithPagination;

    #[Url(except: 'open')]
    public string $status = 'open';

    /** @var array<int|string, string> Admin notes being typed, by report id */
    public array $notes = [];

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function resolve(int $id, string $outcome): void
    {
        $this->authorize('catalog.qc');
        $status = CatalogueReportStatus::tryFrom($outcome);
        $admin = Auth::guard('admin')->user();
        if ($status === null || $status === CatalogueReportStatus::Open || ! $admin instanceof Admin) {
            return;
        }

        $this->validate(["notes.{$id}" => ['nullable', 'string', 'max:300']], [], ["notes.{$id}" => 'note']);
        $report = CatalogueReport::query()->where('status', CatalogueReportStatus::Open)->findOrFail($id);
        $report->resolve($admin, $status, $this->notes[$id] ?? null);

        unset($this->notes[$id], $this->reports, $this->openCount);
        session()->flash('status', 'Report marked '.mb_strtolower($status->label()).'. The store sees it in the app.');
    }

    #[Computed]
    public function openCount(): int
    {
        return CatalogueReport::query()->where('status', CatalogueReportStatus::Open)->count();
    }

    /** @return LengthAwarePaginator<int, CatalogueReport> */
    #[Computed]
    public function reports(): LengthAwarePaginator
    {
        return CatalogueReport::query()
            ->when($this->status !== 'all', fn ($q) => $q->where('status', CatalogueReportStatus::tryFrom($this->status) ?? CatalogueReportStatus::Open))
            ->with(['product', 'variant', 'sellerProfile', 'resolvedBy'])
            ->orderByDesc('id')
            ->paginate(25);
    }
}; ?>

<div class="space-y-6">
    <div>
        <h1 class="text-xl font-bold text-zinc-900 dark:text-white">Catalogue reports</h1>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
            Stores tell you when a shared product's name, size, photo, barcode or veg mark is wrong. Fix the product once
            on its page, then mark the report. The store sees the outcome and your note in the seller app.
        </p>
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/30 dark:text-emerald-200">
            {{ session('status') }}
        </div>
    @endif

    <div class="flex flex-wrap gap-2 text-sm" data-test="report-filters">
        @foreach (['open' => 'Open ('.$this->openCount.')', 'fixed' => 'Fixed', 'not_changed' => 'Not changed', 'all' => 'All'] as $value => $label)
            <button type="button" wire:click="$set('status', '{{ $value }}')"
                    class="rounded-lg px-3 py-1.5 transition {{ $status === $value ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900 font-semibold' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800' }}">
                {{ $label }}
            </button>
        @endforeach
    </div>

    @if ($this->reports->isEmpty())
        <div class="rounded-xl border border-zinc-200 bg-white p-8 text-center text-sm text-zinc-500 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400">
            {{ $status === 'open' ? 'No open reports. Nothing to fix right now.' : 'No reports here.' }}
        </div>
    @else
        <div class="space-y-3">
            @foreach ($this->reports as $report)
                <div wire:key="report-{{ $report->id }}" class="rounded-xl border border-zinc-200 bg-white p-4 text-sm dark:border-zinc-800 dark:bg-zinc-900" data-test="report-row">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="rounded-md bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200">{{ $report->field->label() }}</span>
                                <a href="{{ route('admin.catalog.products', ['search' => $report->product->title, 'status_filter' => 'all']) }}"
                                   class="font-semibold text-zinc-900 hover:underline dark:text-white">
                                    {{ $report->product->title }}
                                </a>
                                @if ($report->variant?->net_quantity)
                                    <span class="text-xs text-zinc-500">{{ \App\Enums\NetQuantityUnit::shopperLabel($report->variant->net_quantity, $report->variant->net_quantity_unit ?? $report->product->net_quantity_unit) }}</span>
                                @endif
                            </div>
                            <p class="text-zinc-700 dark:text-zinc-300">“{{ $report->message }}”</p>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                {{ $report->sellerProfile->store_name ?? 'Unknown store' }} · {{ $report->created_at->diffForHumans() }}
                            </p>
                        </div>
                        @if ($report->status !== \App\Enums\CatalogueReportStatus::Open)
                            <span class="rounded-md px-2 py-0.5 text-xs font-semibold {{ $report->status === \App\Enums\CatalogueReportStatus::Fixed ? 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200' : 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300' }}">
                                {{ $report->status->label() }}
                            </span>
                        @endif
                    </div>

                    @if ($report->status === \App\Enums\CatalogueReportStatus::Open)
                        <div class="mt-3 flex flex-wrap items-center gap-2">
                            <input type="text" wire:model="notes.{{ $report->id }}" maxlength="300"
                                   placeholder="Note for the store (optional)"
                                   class="min-w-64 flex-1 rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-sm dark:border-zinc-700 dark:bg-zinc-950 dark:text-white">
                            <button type="button" wire:click="resolve({{ $report->id }}, 'fixed')"
                                    class="rounded-lg bg-emerald-600 px-3 py-1.5 font-medium text-white hover:bg-emerald-700">
                                Mark fixed
                            </button>
                            <button type="button" wire:click="resolve({{ $report->id }}, 'not_changed')"
                                    class="rounded-lg border border-zinc-300 px-3 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800">
                                Not changed
                            </button>
                        </div>
                        @error("notes.{$report->id}") <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                    @else
                        <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                            {{ $report->resolvedBy?->name ?? 'Admin' }} · {{ $report->resolved_at?->diffForHumans() }}
                            @if ($report->admin_note) · Note: {{ $report->admin_note }} @endif
                        </p>
                    @endif
                </div>
            @endforeach
        </div>

        <div>{{ $this->reports->links() }}</div>
    @endif
</div>
