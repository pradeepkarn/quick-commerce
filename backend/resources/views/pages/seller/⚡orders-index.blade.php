<?php

namespace App\Livewire\Seller;

use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\SellerOrder;
use App\Returns\Models\ReturnRequest;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.seller')] #[Title('Orders')] class extends Component {
    use WithPagination;

    public string $search = '';

    public string $status = 'all';

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function orders()
    {
        $sellerId = auth()->user()->sellerProfile?->id;
        if (! $sellerId) {
            return collect();
        }

        return SellerOrder::with(['order', 'items'])
            ->where('seller_profile_id', $sellerId)
            ->visibleToSeller()
            // "returns": packages with customer returns (read-only for the seller; condition report on the order page)
            ->when($this->status === 'returns', fn (Builder $q) => $q->whereIn('id', ReturnRequest::select('seller_order_id')))
            ->when(! in_array($this->status, ['all', 'returns'], true), function (Builder $q) {
                $q->where('status', $this->status);
            })
            ->when(filled($this->search), function (Builder $q) {
                $term = trim($this->search);
                $q->where(function (Builder $sub) use ($term) {
                    $sub->whereHas('order', fn ($o) => $o->where('order_number', 'like', "%{$term}%"))
                        ->orWhereHas('items', fn ($it) => $it->where('sku', 'like', "%{$term}%")->orWhere('title', 'like', "%{$term}%"));
                });
            })
            ->latest('placed_at')
            ->paginate(15);
    }
}; ?>

<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-xl font-bold tracking-tight text-zinc-900 dark:text-white sm:text-2xl">
                Orders Management
            </h1>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                Process customer orders, update packaging progress, and manage fulfillment.
            </p>
        </div>
        {{-- Opens the Reports page with the matching report picked; the file is built there --}}
        <a href="{{ route('seller.reports.index', ['report' => $status === 'returns' ? 'returns' : 'orders']) }}" wire:navigate data-test="export-orders"
           class="inline-flex items-center gap-1.5 self-start rounded-xl border border-zinc-200 bg-white px-3.5 py-2 text-xs font-bold text-zinc-800 shadow-xs transition hover:bg-zinc-50 sm:self-auto dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
            <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/>
            </svg>
            <span>{{ $status === 'returns' ? 'Export returns' : 'Export orders' }}</span>
        </a>
    </div>

    <!-- Filters & Tabs -->
    <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-2 border-b border-zinc-200 dark:border-zinc-800 pb-3 max-md:-mx-4 max-md:flex-nowrap max-md:overflow-x-auto max-md:px-4 max-md:[&>button]:shrink-0 max-md:[&>button]:whitespace-nowrap" data-test="order-tabs">
            @php
                $tabs = [
                    'all' => 'All Orders',
                    'placed' => 'Placed',
                    'confirmed' => 'Confirmed',
                    'packed' => 'Packed',
                    'shipped' => 'Shipped',
                    'delivered' => 'Delivered',
                    'cancelled' => 'Cancelled',
                    'returns' => 'Returns',
                ];
            @endphp
            @foreach ($tabs as $key => $label)
                <button
                    type="button"
                    wire:click="$set('status', '{{ $key }}')"
                    class="rounded-lg px-3 py-1.5 text-xs font-semibold transition {{ $status === $key ? 'bg-amber-500 text-white shadow-xs' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800' }}"
                >
                    {{ $label }}
                </button>
            @endforeach
        </div>

        <div class="max-w-md">
            <input
                type="text"
                wire:model.live.debounce.300ms="search"
                placeholder="Search by order #, product title or SKU..."
                class="w-full rounded-xl border border-zinc-300 px-3.5 py-2 text-xs shadow-xs dark:border-zinc-700 dark:bg-zinc-900"
            />
        </div>
    </div>

    <!-- Orders Table -->
    <div class="rounded-2xl border border-zinc-200 bg-white shadow-xs dark:border-zinc-800 dark:bg-zinc-900 overflow-hidden">
        @if ($this->orders->isEmpty())
            <div class="p-12 text-center text-sm text-zinc-500 dark:text-zinc-400">
                No orders found matching the current filter.
            </div>
        @else
            {{-- Phones: one card per order, tapping opens it --}}
            @php
                $statusTone = fn ($order) => $order->status->value === 'cancelled' ? 'bg-red-50 text-red-700 dark:bg-red-950/50 dark:text-red-300' : ($order->status->value === 'delivered' ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300' : 'bg-amber-50 text-amber-800 dark:bg-amber-950/50 dark:text-amber-200');
                $withOpenReturn = ReturnRequest::whereIn('seller_order_id', $this->orders->pluck('id'))
                    ->whereIn('status', \App\Returns\Enums\ReturnRequestStatus::activeValues())->pluck('seller_order_id')->flip();
            @endphp
            <ul class="divide-y divide-zinc-100 md:hidden dark:divide-zinc-800" data-test="order-cards">
                @foreach ($this->orders as $sellerOrder)
                    <li wire:key="order-card-{{ $sellerOrder->id }}">
                        <a href="{{ route('seller.orders.show', ['sellerOrder' => $sellerOrder->id]) }}" wire:navigate class="flex items-center gap-3 px-4 py-3.5" data-test="order-card-{{ $sellerOrder->id }}">
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-2">
                                    <p class="truncate text-sm font-bold text-zinc-900 dark:text-white">#{{ $sellerOrder->order->order_number ?? $sellerOrder->id }}</p>
                                    <p class="shrink-0 text-sm font-bold text-zinc-900 dark:text-white">₹{{ number_format($sellerOrder->grand_total / 100) }}</p>
                                </div>
                                <p class="mt-0.5 line-clamp-1 text-xs text-zinc-600 dark:text-zinc-400">{{ $sellerOrder->items->map(fn ($item) => $item->qty.' × '.$item->title)->implode(', ') }}</p>
                                <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                                    <span class="inline-flex rounded-md px-2 py-0.5 text-[11px] font-bold uppercase {{ $statusTone($sellerOrder) }}">{{ $sellerOrder->status->label() }}</span>
                                    @if (isset($withOpenReturn[$sellerOrder->id]))
                                        <span class="inline-flex rounded-md bg-indigo-50 px-2 py-0.5 text-[11px] font-bold text-indigo-700 dark:bg-indigo-950/50 dark:text-indigo-300">Return</span>
                                    @endif
                                    <span class="text-[11px] text-zinc-500">@datetime($sellerOrder->placed_at)</span>
                                </div>
                            </div>
                            <svg class="size-5 shrink-0 text-zinc-400" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                        </a>
                    </li>
                @endforeach
            </ul>

            <div class="hidden overflow-x-auto md:block">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-zinc-200 bg-zinc-50 text-zinc-500 uppercase tracking-wider font-bold dark:border-zinc-800 dark:bg-zinc-800/40 dark:text-zinc-400">
                        <tr>
                            <th class="py-3 px-4">Order #</th>
                            <th class="py-3 px-4">Date</th>
                            <th class="py-3 px-4">Items</th>
                            <th class="py-3 px-4">Order value</th>
                            <th class="py-3 px-4">Status</th>
                            <th class="py-3 px-4 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($this->orders as $sellerOrder)
                            <tr class="hover:bg-zinc-50/50 dark:hover:bg-zinc-800/30 transition">
                                <td class="py-3 px-4 font-bold text-zinc-900 dark:text-white">
                                    {{ $sellerOrder->order->order_number ?? $sellerOrder->id }}
                                </td>
                                <td class="py-3 px-4 text-zinc-600 dark:text-zinc-400">
                                    @datetime($sellerOrder->placed_at)
                                </td>
                                <td class="py-3 px-4 text-zinc-700 dark:text-zinc-300">
                                    {{ $sellerOrder->items->count() }} {{ $sellerOrder->items->count() === 1 ? 'item' : 'items' }}
                                    ({{ $sellerOrder->items->sum('qty') }} units)
                                </td>
                                <td class="py-3 px-4 font-bold text-zinc-900 dark:text-white">
                                    ₹{{ number_format($sellerOrder->grand_total / 100) }}
                                    @if (($sellerOrder->coupon_discount_total ?? 0) > 0)
                                        <span class="block text-[10px] font-normal text-emerald-600 dark:text-emerald-400">
                                            Platform promo: −₹{{ number_format($sellerOrder->coupon_discount_total / 100) }}
                                        </span>
                                    @endif
                                </td>
                                <td class="py-3 px-4">
                                    <span class="inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-bold uppercase {{ $sellerOrder->status->value === 'cancelled' ? 'bg-red-50 text-red-700 dark:bg-red-950/50 dark:text-red-300' : ($sellerOrder->status->value === 'delivered' ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300' : 'bg-amber-50 text-amber-800 dark:bg-amber-950/50 dark:text-amber-200') }}">
                                        {{ $sellerOrder->status->label() }}
                                    </span>
                                    @php $openReturn = ReturnRequest::where('seller_order_id', $sellerOrder->id)->whereIn('status', \App\Returns\Enums\ReturnRequestStatus::activeValues())->first(); @endphp
                                    @if ($openReturn)
                                        <span data-test="open-return-badge" class="ml-1 inline-flex rounded-md bg-indigo-50 px-2 py-0.5 text-[11px] font-bold text-indigo-700 dark:bg-indigo-950/50 dark:text-indigo-300">Return: {{ $openReturn->status->label() }}</span>
                                    @endif
                                    <span class="hidden">
                                    </span>
                                </td>
                                <td class="py-3 px-4 text-right">
                                    <a
                                        href="{{ route('seller.orders.show', ['sellerOrder' => $sellerOrder->id]) }}"
                                        class="rounded-lg border border-zinc-300 px-3 py-1 font-semibold text-zinc-700 hover:bg-zinc-100 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800 transition"
                                        wire:navigate
                                    >
                                        View
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="p-4 border-t border-zinc-100 dark:border-zinc-800">
                {{ $this->orders->links() }}
            </div>
        @endif
    </div>
</div>

