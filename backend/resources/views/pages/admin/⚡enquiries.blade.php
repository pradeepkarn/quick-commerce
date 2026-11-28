<?php

use App\Enquiries\Enums\EnquiryStatus;
use App\Enquiries\Models\Enquiry;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admin → Support → Enquiries: bulk and corporate enquiries (docs/prompts/bulk-orders.md).
 */
new #[Layout('layouts.admin')] #[Title('Bulk & corporate enquiries')] class extends Component {
    use WithPagination;

    #[Url]
    public string $status = 'new';

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function enquiries(): LengthAwarePaginator
    {
        return Enquiry::query()
            ->with('user')
            ->when($this->status !== 'all', fn ($q) => $q->where('status', $this->status))
            ->latest('id')
            ->paginate(20);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function counts(): array
    {
        return Enquiry::query()->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
    }
}; ?>

<div class="space-y-6">
    <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <a href="{{ route('admin.support.index') }}" wire:navigate class="text-xs font-semibold text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">← Support</a>
            <h2 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Bulk & corporate enquiries</h2>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">From the enquiry form on <a href="{{ route('bulk-orders') }}" target="_blank" class="underline">/bulk-orders</a>. Reply in each enquiry's support case.</p>
        </div>
    </div>

    <nav class="flex flex-wrap gap-2 text-xs">
        @foreach ([...array_map(fn ($s) => [$s->value, $s->label()], EnquiryStatus::cases()), ['all', 'All']] as [$value, $label])
            <button type="button" wire:click="$set('status', '{{ $value }}')" data-test="tab-{{ $value }}"
                    class="flex items-center gap-1.5 rounded-lg px-3 py-1.5 transition {{ $status === $value ? 'bg-zinc-900 font-bold text-white dark:bg-white dark:text-zinc-900' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800' }}">
                <span>{{ $label }}</span>
                @if ($value !== 'all')
                    <span class="rounded-full bg-zinc-200 px-1.5 text-[10px] font-bold text-zinc-800 dark:bg-zinc-700 dark:text-zinc-200">{{ $this->counts[$value] ?? 0 }}</span>
                @endif
            </button>
        @endforeach
    </nav>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
        <table class="w-full text-left text-sm">
            <thead class="bg-zinc-50 text-[11px] font-bold uppercase tracking-wider text-zinc-500 dark:bg-zinc-800/60">
                <tr>
                    <th class="px-4 py-3">Enquiry</th>
                    <th class="px-4 py-3">From</th>
                    <th class="px-4 py-3">Occasion</th>
                    <th class="px-4 py-3 text-right">Pieces</th>
                    <th class="px-4 py-3">Needed by</th>
                    <th class="px-4 py-3">Status</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->enquiries as $enquiry)
                    <tr wire:key="e-{{ $enquiry->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/40" data-test="enquiry-row">
                        <td class="px-4 py-3">
                            <a href="{{ route('admin.enquiries.show', $enquiry) }}" wire:navigate class="font-semibold text-emerald-700 hover:underline dark:text-emerald-400">{{ $enquiry->reference }}</a>
                            <span class="block text-xs text-zinc-500">@datetime($enquiry->created_at)</span>
                        </td>
                        <td class="px-4 py-3">
                            <span class="font-medium text-zinc-900 dark:text-white">{{ $enquiry->company_name ?: $enquiry->user?->name }}</span>
                            <span class="block text-xs text-zinc-500">{{ $enquiry->isCompany() ? 'Company' : 'Event or family' }}</span>
                        </td>
                        <td class="px-4 py-3 text-xs">{{ Enquiry::OCCASIONS[$enquiry->occasion] ?? $enquiry->occasion }}</td>
                        <td class="px-4 py-3 text-right font-bold">{{ number_format($enquiry->quantity) }}</td>
                        <td class="px-4 py-3 text-xs">{{ $enquiry->needed_by?->format('j M Y') ?? '—' }}</td>
                        <td class="px-4 py-3 text-xs">{{ $enquiry->status->label() }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-10 text-center text-sm text-zinc-500">No enquiries here.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $this->enquiries->links() }}
</div>
