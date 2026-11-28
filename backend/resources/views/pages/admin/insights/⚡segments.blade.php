<?php

use App\Insights\InsightsReport;
use App\Insights\Models\InsightEvent;
use App\Insights\Models\InsightSegment;
use App\Insights\Models\InsightVisitor;
use App\Insights\SegmentQuery;
use App\Models\Category;
use App\Models\Product;
use App\Models\Vertical;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin → Insights → Segments (docs/prompts/visitor-insights.md, T3): saved groups of visitors by what they did,
 * with a preview and a CSV export for planning.
 */
new #[Layout('layouts.admin')] #[Title('Segments')] class extends Component {
    public const PREVIEW = 50;

    #[Url(as: 'segment', except: 0)]
    public int $selectedId = 0;

    // The form
    public bool $showForm = false;
    public ?int $editingId = null;
    public string $name = '';
    public int $days = 30;
    /** @var list<array{event: string, scope: string, scope_id: int|string|null, min: int|string}> */
    public array $conditions = [];
    public bool $noOrder = false;
    public bool $customersOnly = false;

    #[Computed]
    public function canManage(): bool
    {
        return (bool) Auth::guard('admin')->user()?->can(AdminPermissions::INSIGHTS_MANAGE);
    }

    /**
     * @return Collection<int, array{segment: InsightSegment, counts: array{visitors: int, customers: int}}>
     */
    #[Computed]
    public function segments(): Collection
    {
        $query = app(SegmentQuery::class);

        return InsightSegment::query()->orderBy('name')->get()
            ->map(fn (InsightSegment $segment) => ['segment' => $segment, 'counts' => $query->count($segment->rules)]);
    }

    #[Computed]
    public function selected(): ?InsightSegment
    {
        return $this->selectedId > 0 ? InsightSegment::find($this->selectedId) : null;
    }

    /**
     * @return Collection<int, InsightVisitor>
     */
    #[Computed]
    public function preview(): Collection
    {
        $segment = $this->selected;
        if ($segment === null) {
            return collect();
        }
        $since = now()->subDays(SegmentQuery::normalise($segment->rules)['days']);

        return app(SegmentQuery::class)->visitors($segment->rules)
            ->with('user:id,name,email,phone')
            ->withCount(['events as period_events' => fn ($q) => $q->where('created_at', '>=', $since)])
            ->orderByDesc('last_seen_at')
            ->limit(self::PREVIEW)
            ->get();
    }

    /**
     * Options for the "in a category / of a type" lists.
     *
     * @return array{categories: Collection<int, string>, verticals: Collection<int, string>}
     */
    #[Computed]
    public function scopeOptions(): array
    {
        return [
            'categories' => Category::query()->orderBy('name')->pluck('name', 'id'),
            'verticals' => Vertical::query()->orderBy('name')->pluck('name', 'id'),
        ];
    }

    public function select(int $id): void
    {
        $this->selectedId = $id;
        $this->showForm = false;
        unset($this->selected, $this->preview);
    }

    public function newSegment(): void
    {
        $this->authorize(AdminPermissions::INSIGHTS_MANAGE);
        $this->resetErrorBag();
        $this->editingId = null;
        $this->name = '';
        $this->days = 30;
        $this->conditions = [['event' => 'product_view', 'scope' => 'any', 'scope_id' => null, 'min' => 1]];
        $this->noOrder = false;
        $this->customersOnly = false;
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $this->authorize(AdminPermissions::INSIGHTS_MANAGE);
        $segment = InsightSegment::findOrFail($id);
        $rules = SegmentQuery::normalise($segment->rules);
        $this->resetErrorBag();
        $this->editingId = $segment->id;
        $this->name = $segment->name;
        $this->days = $rules['days'];
        $this->conditions = $rules['conditions'] ?: [['event' => 'product_view', 'scope' => 'any', 'scope_id' => null, 'min' => 1]];
        $this->noOrder = $rules['no_order'];
        $this->customersOnly = $rules['customers_only'];
        $this->showForm = true;
    }

    public function addCondition(): void
    {
        if (count($this->conditions) < 3) {
            $this->conditions[] = ['event' => 'product_view', 'scope' => 'any', 'scope_id' => null, 'min' => 1];
        }
    }

    public function removeCondition(int $index): void
    {
        unset($this->conditions[$index]);
        $this->conditions = array_values($this->conditions);
    }

    public function save(): void
    {
        $this->authorize(AdminPermissions::INSIGHTS_MANAGE);
        $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'days' => ['required', 'integer', 'min:1', 'max:365'],
            'conditions' => ['required', 'array', 'min:1', 'max:3'],
            'conditions.*.event' => ['required', 'in:'.implode(',', array_keys(SegmentQuery::EVENTS))],
            'conditions.*.min' => ['required', 'integer', 'min:1', 'max:1000'],
        ], [], ['conditions' => 'at least one condition']);

        foreach ($this->conditions as $i => $condition) {
            if (($condition['scope'] ?? 'any') !== 'any' && ! is_numeric($condition['scope_id'] ?? null)) {
                $this->addError("conditions.{$i}.scope_id", 'Choose which one.');

                return;
            }
            if (($condition['scope'] ?? 'any') === 'product' && ! Product::whereKey((int) $condition['scope_id'])->exists()) {
                $this->addError("conditions.{$i}.scope_id", 'No product has that ID.');

                return;
            }
        }

        $rules = SegmentQuery::normalise([
            'days' => $this->days,
            'conditions' => $this->conditions,
            'no_order' => $this->noOrder,
            'customers_only' => $this->customersOnly,
        ]);

        $segment = $this->editingId ? InsightSegment::findOrFail($this->editingId) : new InsightSegment(['created_by_admin_id' => Auth::guard('admin')->id()]);
        $segment->fill(['name' => trim($this->name), 'rules' => $rules])->save();

        AdminActivityLogger::log($this->editingId ? 'insights.segment_updated' : 'insights.segment_created', $segment, ['rules' => $rules]);

        $this->showForm = false;
        $this->selectedId = $segment->id;
        unset($this->segments, $this->selected, $this->preview);
    }

    public function delete(int $id): void
    {
        $this->authorize(AdminPermissions::INSIGHTS_MANAGE);
        $segment = InsightSegment::findOrFail($id);
        AdminActivityLogger::log('insights.segment_deleted', $segment, ['name' => $segment->name]);
        $segment->delete();
        if ($this->selectedId === $id) {
            $this->selectedId = 0;
        }
        unset($this->segments, $this->selected, $this->preview);
    }

    public function addExamples(): void
    {
        $this->authorize(AdminPermissions::INSIGHTS_MANAGE);
        foreach (SegmentQuery::examples() as $example) {
            InsightSegment::firstOrCreate(['name' => $example['name']], ['rules' => $example['rules'], 'created_by_admin_id' => Auth::guard('admin')->id()]);
        }
        unset($this->segments);
    }

    public function export(): StreamedResponse
    {
        $this->authorize(AdminPermissions::INSIGHTS_MANAGE);
        $segment = $this->selected;
        abort_if($segment === null, 404);

        $query = app(SegmentQuery::class);
        $since = now()->subDays(SegmentQuery::normalise($segment->rules)['days']);
        $tz = (string) config('app.display_timezone', 'Asia/Kolkata');

        AdminActivityLogger::log('insights.segment_exported', $segment, $query->count($segment->rules));

        return response()->streamDownload(function () use ($query, $segment, $since, $tz) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['visitor_id', 'customer_name', 'email', 'mobile', 'device', 'came_from', 'first_seen', 'last_seen', 'events_in_period']);
            $query->visitors($segment->rules)
                ->with('user:id,name,email,phone')
                ->withCount(['events as period_events' => fn ($q) => $q->where('created_at', '>=', $since)])
                ->orderBy('id')
                ->chunk(500, function ($visitors) use ($out, $tz) {
                    foreach ($visitors as $visitor) {
                        fputcsv($out, array_map([SegmentQuery::class, 'csvSafe'], [
                            $visitor->id,
                            $visitor->user?->name,
                            $visitor->user?->email,
                            $visitor->user?->phone,
                            $visitor->device,
                            $visitor->utm_source ?? InsightsReport::sourceName($visitor->referrer),
                            $visitor->first_seen_at?->setTimezone($tz)->format('Y-m-d H:i'),
                            $visitor->last_seen_at?->setTimezone($tz)->format('Y-m-d H:i'),
                            (string) $visitor->period_events,
                        ]));
                    }
                });
            fclose($out);
        }, 'segment-'.\Illuminate\Support\Str::slug($segment->name).'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * A segment's rules in words.
     *
     * @param  array<string, mixed>  $rules
     */
    public function describe(array $rules): string
    {
        $rules = SegmentQuery::normalise($rules);
        $names = $this->scopeOptions;
        $parts = [];
        foreach ($rules['conditions'] as $c) {
            $what = SegmentQuery::EVENTS[$c['event']];
            $where = match ($c['scope']) {
                'category' => ' in '.($names['categories'][$c['scope_id']] ?? 'category #'.$c['scope_id']),
                'vertical' => ' of type '.($names['verticals'][$c['scope_id']] ?? '#'.$c['scope_id']),
                'product' => ' "'.(Product::whereKey($c['scope_id'])->value('title') ?? 'product #'.$c['scope_id']).'"',
                default => '',
            };
            $parts[] = $what.$where.($c['min'] > 1 ? ' '.$c['min'].'+ times' : '');
        }

        return implode(' and ', $parts).' in the last '.$rules['days'].' days'
            .($rules['no_order'] ? ', no order' : '')
            .($rules['customers_only'] ? ', signed-in customers only' : '');
    }
}; ?>

@php
    $inputClass = 'mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white';
    $tz = (string) config('app.display_timezone', 'Asia/Kolkata');
    $selected = $this->selected;
@endphp

<div class="space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-zinc-200 pb-5 dark:border-zinc-800">
        <div>
            <a href="{{ route('admin.insights.dashboard') }}" wire:navigate class="text-xs font-medium text-zinc-500 hover:text-zinc-900 dark:hover:text-white">← Insights</a>
            <h1 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Segments</h1>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">
                Groups of visitors by what they did, such as "left something in the cart" or "viewed rattles 3+ times, no order".
                Only visitors who allowed personalisation are in them.
            </p>
        </div>
        @if ($this->canManage)
            <div class="flex gap-2">
                <button type="button" wire:click="addExamples" data-test="segments-examples" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-sm font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">Add examples</button>
                <button type="button" wire:click="newSegment" data-test="segments-new" class="rounded-lg bg-zinc-900 px-3 py-1.5 text-sm font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900">New segment</button>
            </div>
        @endif
    </div>

    @if ($showForm)
        <form wire:submit="save" class="space-y-4 rounded-xl border border-emerald-200 bg-emerald-50/40 p-5 dark:border-emerald-900/50 dark:bg-emerald-950/20" data-test="segment-form">
            <div class="grid gap-4 sm:grid-cols-3">
                <div class="sm:col-span-2">
                    <label for="s-name" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Name *</label>
                    <input wire:model="name" id="s-name" type="text" maxlength="120" placeholder="Viewed rattles 3+ times, no order" class="{{ $inputClass }}" />
                    @error('name') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="s-days" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">In the last (days)</label>
                    <input wire:model="days" id="s-days" type="number" min="1" max="365" class="{{ $inputClass }}" />
                    @error('days') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="space-y-3">
                <p class="text-xs font-medium text-zinc-700 dark:text-zinc-300">Visitors who… (all must match)</p>
                @foreach ($conditions as $i => $condition)
                    <div class="flex flex-wrap items-end gap-2 rounded-lg border border-zinc-200 bg-white p-3 dark:border-zinc-700 dark:bg-zinc-900" wire:key="cond-{{ $i }}">
                        <div class="min-w-48 flex-1">
                            <label class="block text-[11px] text-zinc-500">Did</label>
                            <select wire:model.live="conditions.{{ $i }}.event" class="{{ $inputClass }}">
                                @foreach (\App\Insights\SegmentQuery::EVENTS as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        @if (in_array($condition['event'] ?? '', \App\Insights\SegmentQuery::SCOPED, true))
                            <div class="min-w-40">
                                <label class="block text-[11px] text-zinc-500">Which</label>
                                <select wire:model.live="conditions.{{ $i }}.scope" class="{{ $inputClass }}">
                                    @foreach (\App\Insights\SegmentQuery::SCOPES as $key => $label)
                                        @continue(($condition['event'] ?? '') === 'category_view' && $key === 'product')
                                        <option value="{{ $key }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            @if (($condition['scope'] ?? 'any') === 'category' || ($condition['scope'] ?? 'any') === 'vertical')
                                <div class="min-w-48 flex-1">
                                    <label class="block text-[11px] text-zinc-500">{{ $condition['scope'] === 'category' ? 'Category' : 'Product type' }}</label>
                                    <select wire:model="conditions.{{ $i }}.scope_id" class="{{ $inputClass }}">
                                        <option value="">Choose…</option>
                                        @foreach ($this->scopeOptions[$condition['scope'] === 'category' ? 'categories' : 'verticals'] as $id => $label)
                                            <option value="{{ $id }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    @error("conditions.$i.scope_id") <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                                </div>
                            @elseif (($condition['scope'] ?? 'any') === 'product')
                                <div class="w-36">
                                    <label class="block text-[11px] text-zinc-500">Product ID</label>
                                    <input wire:model="conditions.{{ $i }}.scope_id" type="number" min="1" class="{{ $inputClass }}" />
                                    @error("conditions.$i.scope_id") <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                                </div>
                            @endif
                        @endif
                        <div class="w-24">
                            <label class="block text-[11px] text-zinc-500">At least (times)</label>
                            <input wire:model="conditions.{{ $i }}.min" type="number" min="1" max="1000" class="{{ $inputClass }}" />
                        </div>
                        @if (count($conditions) > 1)
                            <button type="button" wire:click="removeCondition({{ $i }})" class="mb-1 text-xs font-medium text-red-600 hover:underline">Remove</button>
                        @endif
                    </div>
                @endforeach
                @error('conditions') <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                @if (count($conditions) < 3)
                    <button type="button" wire:click="addCondition" class="text-xs font-semibold text-zinc-700 underline dark:text-zinc-300">+ And also…</button>
                @endif
            </div>

            <div class="flex flex-wrap gap-6 text-sm text-zinc-700 dark:text-zinc-300">
                <label class="flex items-center gap-2"><input wire:model="noOrder" type="checkbox" class="rounded border-zinc-300" /> Did not place an order in those days</label>
                <label class="flex items-center gap-2"><input wire:model="customersOnly" type="checkbox" class="rounded border-zinc-300" /> Signed-in customers only</label>
            </div>

            <div class="flex gap-2">
                <button type="submit" data-test="segment-save" class="rounded-lg bg-zinc-900 px-4 py-2 text-sm font-semibold text-white dark:bg-white dark:text-zinc-900">Save segment</button>
                <button type="button" wire:click="$set('showForm', false)" class="rounded-lg border border-zinc-300 px-4 py-2 text-sm font-semibold dark:border-zinc-700">Cancel</button>
            </div>
        </form>
    @endif

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
        <table class="min-w-full text-left text-sm" data-test="segments-table">
            <thead class="bg-zinc-50 text-xs text-zinc-500 dark:bg-zinc-800/50">
                <tr><th class="px-4 py-2 font-semibold">Segment</th><th class="px-4 py-2 text-right font-semibold">Visitors</th><th class="px-4 py-2 text-right font-semibold">Customers</th><th class="px-4 py-2"></th></tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->segments as $row)
                    <tr class="{{ $selectedId === $row['segment']->id ? 'bg-emerald-50/60 dark:bg-emerald-950/20' : '' }}">
                        <td class="px-4 py-2">
                            <button type="button" wire:click="select({{ $row['segment']->id }})" class="text-left font-medium text-zinc-900 hover:underline dark:text-white">{{ $row['segment']->name }}</button>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $this->describe($row['segment']->rules) }}</p>
                        </td>
                        <td class="px-4 py-2 text-right font-semibold">{{ number_format($row['counts']['visitors']) }}</td>
                        <td class="px-4 py-2 text-right">{{ number_format($row['counts']['customers']) }}</td>
                        <td class="whitespace-nowrap px-4 py-2 text-right text-xs">
                            @if ($this->canManage)
                                <button type="button" wire:click="edit({{ $row['segment']->id }})" class="font-medium text-zinc-600 hover:underline dark:text-zinc-300">Edit</button>
                                <button type="button" wire:click="delete({{ $row['segment']->id }})" wire:confirm="Delete this segment? The visitors and their data stay." class="ml-2 font-medium text-red-600 hover:underline">Delete</button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-6 text-center text-sm text-zinc-500">No segments yet.{{ $this->canManage ? ' Add the examples to start.' : '' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($selected)
        <div class="space-y-3" data-test="segment-preview">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-base font-semibold text-zinc-900 dark:text-white">{{ $selected->name }}</h2>
                @if ($this->canManage)
                    <button type="button" wire:click="export" data-test="segment-export" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-sm font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">Export CSV</button>
                @endif
            </div>
            <p class="text-xs text-zinc-500 dark:text-zinc-400">
                For planning only. Do not send offers to these people until they have agreed to marketing messages (coming next). Exports are logged.
            </p>
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-zinc-50 text-xs text-zinc-500 dark:bg-zinc-800/50">
                        <tr><th class="px-4 py-2 font-semibold">Visitor</th><th class="px-4 py-2 font-semibold">Customer</th><th class="px-4 py-2 font-semibold">Device</th><th class="px-4 py-2 font-semibold">Last seen</th><th class="px-4 py-2 text-right font-semibold">Events</th></tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($this->preview as $visitor)
                            <tr>
                                <td class="px-4 py-2"><a href="{{ route('admin.insights.visitor', $visitor->id) }}" wire:navigate class="font-mono text-xs underline">{{ \Illuminate\Support\Str::substr($visitor->id, -8) }}</a></td>
                                <td class="px-4 py-2">{{ $visitor->user ? $visitor->user->name.' ('.($visitor->user->email ?? $visitor->user->phone).')' : '—' }}</td>
                                <td class="px-4 py-2 capitalize">{{ $visitor->device ?? '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-xs">{{ $visitor->last_seen_at?->setTimezone($tz)->format('j M, g:i a') }}</td>
                                <td class="px-4 py-2 text-right">{{ number_format((int) $visitor->period_events) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-4 py-6 text-center text-sm text-zinc-500">Nobody matches yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($this->preview->count() >= $this::PREVIEW)
                <p class="text-xs text-zinc-500">Showing the {{ $this::PREVIEW }} most recent. The export has everyone.</p>
            @endif
        </div>
    @endif
</div>
