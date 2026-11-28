<?php

namespace App\Livewire\Admin;

use App\Makers\Models\MakerPurchaseOrder;
use App\Support\AdminPermissions;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admin → Makers → Purchase orders (docs/prompts/artisan-makers.md, A3).
 */
new #[Layout('layouts.admin')] #[Title('Maker purchase orders')] class extends Component {
    use WithPagination;

    #[Url]
    public string $status = 'open';

    public function mount(): void
    {
        $this->authorize(AdminPermissions::MAKERS_VIEW);
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function purchaseOrders()
    {
        return MakerPurchaseOrder::query()->with('maker', 'lines')
            ->when($this->status === 'open', fn ($q) => $q->whereIn('status', ['raised', 'in_production', 'dispatched', 'received']))
            ->when(array_key_exists($this->status, MakerPurchaseOrder::STATUSES), fn ($q) => $q->where('status', $this->status))
            ->latest()
            ->paginate(25);
    }
}; ?>

<div class="space-y-6" data-test="maker-purchase-orders">
    <div>
        <a href="{{ route('admin.makers.index') }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">← Makers</a>
        <h1 class="mt-1 text-xl font-extrabold text-zinc-900 dark:text-white">Maker purchase orders</h1>
        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Raised by themselves when a customer orders a maker's product, or by you for stock. Pieces come to Faridabad, pass QC, and are then ours.</p>
    </div>

    <div class="flex flex-wrap gap-2 text-xs">
        @foreach (['open' => 'Open', 'qc_passed' => 'Bought', 'qc_failed' => 'QC failed', 'cancelled' => 'Cancelled', 'all' => 'All'] as $value => $label)
            <button type="button" wire:click="$set('status', '{{ $value }}')" class="rounded-lg px-3 py-1.5 font-semibold {{ $status === $value ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'border border-zinc-300 text-zinc-700 dark:border-zinc-700 dark:text-zinc-300' }}">{{ $label }}</button>
        @endforeach
    </div>

    <div class="overflow-x-auto rounded-2xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
        <table class="min-w-full text-xs">
            <thead class="bg-zinc-50 text-left text-zinc-500 dark:bg-zinc-800/50 dark:text-zinc-400">
                <tr><th class="px-4 py-2">Number</th><th class="px-4 py-2">Maker</th><th class="px-4 py-2">Pieces</th><th class="px-4 py-2">For</th><th class="px-4 py-2 text-right">We buy for</th><th class="px-4 py-2">Status</th><th class="px-4 py-2">Raised</th></tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->purchaseOrders as $po)
                    <tr data-test="po-row">
                        <td class="px-4 py-2"><a href="{{ route('admin.makers.purchase-orders.show', $po) }}" wire:navigate class="font-mono font-semibold text-zinc-900 hover:underline dark:text-white">{{ $po->number }}</a></td>
                        <td class="px-4 py-2">{{ $po->maker->name }}</td>
                        <td class="px-4 py-2 text-zinc-600 dark:text-zinc-300">{{ $po->lines->map(fn ($l) => $l->qty.' × '.$l->title)->implode(', ') }}</td>
                        <td class="px-4 py-2 text-zinc-500">{{ $po->order_id ? 'Customer order' : 'Stock' }}</td>
                        <td class="px-4 py-2 text-right">₹{{ number_format($po->total_paise / 100, 2) }}</td>
                        <td class="px-4 py-2 font-semibold">{{ \App\Makers\Models\MakerPurchaseOrder::STATUSES[$po->status] ?? $po->status }}</td>
                        <td class="px-4 py-2 text-zinc-500">@date($po->created_at)</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-4 py-6 text-center text-zinc-500">No purchase orders here.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->purchaseOrders->links() }}
</div>
