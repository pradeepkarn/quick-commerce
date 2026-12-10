<?php

use App\Catalog\Models\PackRead;
use App\Catalog\PhotoRead\PackFields;
use App\Catalog\PhotoRead\PackReadFailed;
use App\Catalog\PhotoRead\PackReadService;
use App\Models\Admin;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/*
| Snap to add (docs/prompts/catalogue-templates.md, T6): run your own pack photos through the reader to check its
| accuracy before switching it on for sellers, and see what the reads cost.
*/
new #[Layout('layouts.admin')] #[Title('Snap to add')] class extends Component {
    use WithFileUploads, WithPagination;

    /** @var array<int, mixed> */
    public array $photos = [];

    /** @var array<string, array{value: string|int|float|null, sure: bool}>|null */
    public ?array $result = null;

    public ?string $resultMeta = null;

    public ?string $failure = null;

    public function read(PackReadService $reads): void
    {
        $this->authorize('catalog.qc');
        $this->validate([
            'photos' => ['required', 'array', 'min:1', 'max:'.(int) config('photo_read.max_photos', 4)],
            'photos.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], ['photos.required' => 'Add at least one photo of a pack.']);

        $this->result = null;
        $this->failure = null;
        $provider = (string) config('photo_read.provider');
        if (blank(config("photo_read.providers.{$provider}.key"))) {
            $this->failure = 'No API key: set GEMINI_API_KEY in the server .env (paid tier).';

            return;
        }
        if ($reads->remainingToday(null) < 1) {
            $this->failure = 'The site\'s daily limit of reads is used up.';

            return;
        }

        try {
            $admin = Auth::guard('admin')->user();
            $read = $reads->read(array_values($this->photos), null, $admin instanceof Admin ? $admin : null, PackRead::SOURCE_ADMIN_TEST);
            $this->result = $read->fields;
            $this->resultMeta = $read->model.' · '.number_format($read->input_tokens).' in / '.number_format($read->output_tokens).' out tokens · '.$this->money($read->cost_micro_usd);
        } catch (PackReadFailed $e) {
            $this->failure = $e->getMessage().($e->detail !== '' ? ' ('.$e->detail.')' : '');
        }
        $this->photos = [];
        unset($this->spend, $this->info);
    }

    /** "$0.0083 (≈ ₹0.74)" from millionths of a dollar. */
    public function money(?int $microUsd): string
    {
        if ($microUsd === null) {
            return 'no price in config';
        }
        $usd = $microUsd / 1_000_000;

        return '$'.number_format($usd, 4).' (≈ ₹'.number_format($usd * (float) config('photo_read.usd_to_inr', 90), 2).')';
    }

    /** @return array{label: string, rows: list<array{model: string, reads: int, failed: int, input: int, output: int, cost: int|null}>} */
    private function month(\Carbon\CarbonInterface $start): array
    {
        $rows = PackRead::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $start->copy()->addMonth())
            // Column names avoid MySQL reserved words: "reads" broke this page (500) on the live MySQL server
            ->selectRaw("model, count(*) as read_count, sum(case when status = 'failed' then 1 else 0 end) as failed_count, sum(input_tokens) as input_total, sum(output_tokens) as output_total, sum(cost_micro_usd) as cost_total, sum(case when cost_micro_usd is null then 1 else 0 end) as unpriced_count")
            ->groupBy('model')
            ->get()
            ->map(fn ($r) => [
                'model' => (string) $r->model,
                'reads' => (int) $r->read_count,
                'failed' => (int) $r->failed_count,
                'input' => (int) $r->input_total,
                'output' => (int) $r->output_total,
                'cost' => (int) $r->unpriced_count === (int) $r->read_count ? null : (int) $r->cost_total,
            ])
            ->values()
            ->all();

        return ['label' => $start->format('F Y'), 'rows' => $rows];
    }

    /** @return list<array{label: string, rows: list<array{model: string, reads: int, failed: int, input: int, output: int, cost: int|null}>}> */
    #[Computed]
    public function spend(): array
    {
        $this->authorize('catalog.qc');

        return [$this->month(now()->startOfMonth()), $this->month(now()->startOfMonth()->subMonth())];
    }

    /** What the page shows: on or off, the reader, today's count and the latest reads. @return array<string, mixed> */
    #[Computed]
    public function info(): array
    {
        $this->authorize('catalog.qc');
        $reads = app(PackReadService::class);
        $provider = (string) config('photo_read.provider');

        return [
            'enabled' => $reads->enabled(),
            'switchedOn' => (bool) config('photo_read.enabled'),
            'hasKey' => filled(config("photo_read.providers.{$provider}.key")),
            'provider' => $provider,
            'model' => $reads->reader()->model(),
            'today' => PackRead::query()->where('created_at', '>=', today())->count(),
            'labels' => PackFields::FIELDS,
            'recent' => PackRead::query()->with(['sellerProfile', 'user', 'product'])->latest('id')->paginate(20),
        ];
    }
}; ?>

@php
    $pageInfo = $this->info;
    extract($pageInfo);
@endphp

<div class="space-y-6">
    <div>
        <h2 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Snap to add</h2>
        <p class="text-sm text-zinc-500 dark:text-zinc-400">
            Sellers photograph a pack and AI fills the product form; they check every field and our team still approves the product.
            Test it on your own packs here before switching it on.
        </p>
    </div>

    <div class="grid gap-4 sm:grid-cols-3">
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
            <div class="text-xs font-semibold uppercase tracking-wider text-zinc-500">For sellers</div>
            <div class="mt-1 text-lg font-bold {{ $enabled ? 'text-green-700 dark:text-green-400' : 'text-zinc-900 dark:text-white' }}">{{ $enabled ? 'On' : 'Off' }}</div>
            <p class="mt-1 text-xs text-zinc-500">
                @if ($enabled)
                    The seller app shows Snap to add.
                @elseif (! $hasKey)
                    No key yet: set <code>GEMINI_API_KEY</code> in the server <code>.env</code> (paid tier).
                @else
                    Key set. Switch on with <code>PHOTO_READ_ENABLED=true</code> in <code>.env</code>.
                @endif
            </p>
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
            <div class="text-xs font-semibold uppercase tracking-wider text-zinc-500">Reader</div>
            <div class="mt-1 text-lg font-bold text-zinc-900 dark:text-white">{{ ucfirst($provider) }} · {{ $model }}</div>
            <p class="mt-1 text-xs text-zinc-500">Change with <code>PHOTO_READ_MODEL</code> in <code>.env</code>.</p>
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
            <div class="text-xs font-semibold uppercase tracking-wider text-zinc-500">Reads today</div>
            <div class="mt-1 text-lg font-bold text-zinc-900 dark:text-white">{{ $today }} / {{ config('photo_read.daily_limit_site') }}</div>
            <p class="mt-1 text-xs text-zinc-500">Up to {{ config('photo_read.daily_limit_per_seller') }} a day per seller.</p>
        </div>
    </div>

    <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
        <h3 class="text-base font-semibold text-zinc-900 dark:text-white">Test on your own packs</h3>
        <p class="mt-1 text-xs text-zinc-500">Up to {{ config('photo_read.max_photos') }} photos of one pack: front, back label, the side with net quantity, MRP and FSSAI. Each test is a real read and is counted in the spend below.</p>

        <form wire:submit="read" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center">
            <input wire:model="photos" type="file" multiple accept="image/jpeg,image/png,image/webp" data-test="photo-read-files"
                   class="block w-full text-xs text-zinc-500 file:mr-4 file:py-1.5 file:px-3 file:rounded-md file:border-0 file:text-xs file:font-semibold file:bg-zinc-100 file:text-zinc-700 hover:file:bg-zinc-200 dark:file:bg-zinc-800 dark:file:text-zinc-300" />
            <button type="submit" wire:loading.attr="disabled" data-test="photo-read-submit"
                    class="shrink-0 rounded-lg bg-zinc-900 px-4 py-2 text-sm font-semibold text-white hover:bg-zinc-800 disabled:opacity-50 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100 transition shadow-xs">
                <span wire:loading.remove wire:target="read">Read the pack</span>
                <span wire:loading wire:target="read">Reading…</span>
            </button>
        </form>
        @error('photos') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        @error('photos.*') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror

        @if ($failure)
            <div class="mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900/50 dark:bg-red-950/30 dark:text-red-300">{{ $failure }}</div>
        @endif

        @if ($result)
            <p class="mt-4 text-xs text-zinc-500">{{ $resultMeta }}</p>
            <div class="mt-2 overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-800">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-zinc-200 bg-zinc-50 text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:border-zinc-800 dark:bg-zinc-800/50 dark:text-zinc-400">
                        <tr><th class="px-4 py-2">Field</th><th class="px-4 py-2">Read</th><th class="px-4 py-2">Sure</th></tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                        @foreach ($labels as $field => $what)
                            @php($item = $result[$field] ?? ['value' => null, 'sure' => false])
                            <tr>
                                <td class="px-4 py-2 font-medium text-zinc-700 dark:text-zinc-300" title="{{ $what }}">{{ $field }}</td>
                                <td class="px-4 py-2 text-zinc-900 dark:text-white">
                                    @if ($item['value'] === null)
                                        <span class="text-zinc-400">not read</span>
                                    @elseif ($field === 'mrp')
                                        ₹{{ number_format(((int) $item['value']) / 100, 2) }}
                                    @else
                                        {{ $item['value'] }}
                                    @endif
                                </td>
                                <td class="px-4 py-2">
                                    @if ($item['value'] !== null)
                                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $item['sure'] ? 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' }}">{{ $item['sure'] ? 'Sure' : 'Check' }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
        <h3 class="text-base font-semibold text-zinc-900 dark:text-white">Spend</h3>
        <p class="mt-1 text-xs text-zinc-500">Worked out from the tokens each read used and the prices in <code>config/photo_read.php</code>. Your Google bill is the real figure.</p>
        @foreach ($this->spend as $month)
            <div class="mt-4">
                <div class="text-sm font-semibold text-zinc-700 dark:text-zinc-300">{{ $month['label'] }}</div>
                @if ($month['rows'] === [])
                    <p class="text-xs text-zinc-400">No reads.</p>
                @else
                    <table class="mt-1 w-full text-left text-sm" data-test="photo-read-spend">
                        <thead class="text-xs text-zinc-500"><tr><th class="py-1">Model</th><th class="py-1">Reads</th><th class="py-1">Failed</th><th class="py-1">Tokens in / out</th><th class="py-1">Cost</th><th class="py-1">Per read</th></tr></thead>
                        <tbody>
                            @foreach ($month['rows'] as $row)
                                <tr class="text-zinc-900 dark:text-white">
                                    <td class="py-1">{{ $row['model'] }}</td>
                                    <td class="py-1">{{ number_format($row['reads']) }}</td>
                                    <td class="py-1">{{ number_format($row['failed']) }}</td>
                                    <td class="py-1">{{ number_format($row['input']) }} / {{ number_format($row['output']) }}</td>
                                    <td class="py-1">{{ $this->money($row['cost']) }}</td>
                                    <td class="py-1">{{ $row['cost'] === null ? '-' : $this->money(intdiv($row['cost'], max(1, $row['reads']))) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        @endforeach
    </div>

    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-zinc-200 bg-zinc-50 text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:border-zinc-800 dark:bg-zinc-800/50 dark:text-zinc-400">
                    <tr>
                        <th class="px-6 py-3.5">When</th>
                        <th class="px-6 py-3.5">By</th>
                        <th class="px-6 py-3.5">Read</th>
                        <th class="px-6 py-3.5">Tokens</th>
                        <th class="px-6 py-3.5">Cost</th>
                        <th class="px-6 py-3.5">Product</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($recent as $r)
                        <tr>
                            <td class="px-6 py-3 text-zinc-500">{{ $r->created_at->format('d M, H:i') }}</td>
                            <td class="px-6 py-3 text-zinc-900 dark:text-white">{{ $r->source === 'admin_test' ? 'Admin test' : ($r->sellerProfile->store_name ?? 'Seller') }}</td>
                            <td class="px-6 py-3">
                                @if ($r->status === 'read')
                                    <span class="text-zinc-900 dark:text-white">{{ $r->field('name') ?? 'No name read' }}</span>
                                @else
                                    <span class="text-red-600 dark:text-red-400" title="{{ $r->error }}">Failed</span>
                                @endif
                            </td>
                            <td class="px-6 py-3 text-zinc-500">{{ number_format($r->input_tokens) }} / {{ number_format($r->output_tokens) }}</td>
                            <td class="px-6 py-3 text-zinc-500">{{ $this->money($r->cost_micro_usd) }}</td>
                            <td class="px-6 py-3 text-zinc-500">{{ $r->product?->title ?? '-' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-6 py-8 text-center text-sm text-zinc-400">No reads yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($recent->hasPages())
            <div class="border-t border-zinc-200 px-6 py-4 dark:border-zinc-800">{{ $recent->links() }}</div>
        @endif
    </div>
</div>
