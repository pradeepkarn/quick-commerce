<?php

namespace App\Livewire\Seller;

use App\Models\CustomerOrder;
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

    public string $appStatus = 'all';

    private const APP_FLOW = ['placed', 'accepted', 'picking', 'packed', 'rider_assigned', 'picked_up', 'delivered'];

    private const APP_LABELS = [
        'placed' => 'Order placed',
        'accepted' => 'Accepted',
        'picking' => 'Packing',
        'packed' => 'Packed',
        'rider_assigned' => 'Rider Assigned',
        'picked_up' => 'On the way',
        'arriving' => 'On the way',
        'delivered' => 'Delivered',
        'cancelled' => 'Cancelled',
    ];

    public function nextAppStatus(string $current): ?string
    {
        if ($current === 'arriving') {
            return 'delivered';
        }
        $idx = array_search($current, self::APP_FLOW, true);
        if ($idx === false || $idx + 1 >= count(self::APP_FLOW)) {
            return null;
        }

        return self::APP_FLOW[$idx + 1];
    }

    public function appStatusLabel(string $status): string
    {
        return self::APP_LABELS[$status] ?? ucfirst($status);
    }

    public function advanceAppOrder(string $orderId): void
    {
        $order = CustomerOrder::query()->find($orderId);
        if (! $order) {
            return;
        }

        $next = $this->nextAppStatus($order->status);
        if (! $next) {
            return;
        }

        $timeline = $order->timeline ?? [];
        $timeline[] = [
            'status' => $next,
            'label' => self::APP_LABELS[$next] ?? ucfirst($next),
            'at' => now()->toIso8601String(),
        ];

        $order->status = $next;
        $order->timeline = $timeline;
        if ($next === 'delivered') {
            $order->delivered_at = now();
            if ($order->payment_method === 'cod' && $order->payment_status === 'pending') {
                $order->payment_status = 'paid';
            }
        }
        $order->save();
    }

    #[Computed]
    public function appOrders()
    {
        return CustomerOrder::query()
            ->with(['user', 'items'])
            ->when($this->appStatus !== 'all', fn (Builder $q) => $q->where('status', $this->appStatus))
            ->when(filled($this->search), function (Builder $q) {
                $term = trim($this->search);
                $q->where(function (Builder $sub) use ($term) {
                    $sub->where('order_number', 'like', "%{$term}%")
                        ->orWhereHas('user', fn ($u) => $u->where('phone', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"));
                });
            })
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();
    }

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

    <!-- Quick-Commerce App Orders -->
    <div class="space-y-4 rounded-2xl border border-violet-200 bg-white p-5 shadow-xs dark:border-violet-900/50 dark:bg-zinc-900">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h2 class="text-base font-bold text-zinc-900 dark:text-white">Quick-Commerce Orders ({{ $this->appOrders->count() }})</h2>
                <p class="text-xs text-zinc-500">Live mobile app orders — advance status as you pick, pack, and dispatch.</p>
            </div>
            <input
                type="text"
                wire:model.live.debounce.300ms="search"
                placeholder="Search order # or phone..."
                class="w-full sm:w-64 rounded-xl border border-zinc-300 px-3.5 py-2 text-xs shadow-xs dark:border-zinc-700 dark:bg-zinc-900"
            />
        </div>
        <div class="flex flex-wrap gap-1.5">
            @foreach (['all' => 'All', 'accepted' => 'Accepted', 'picking' => 'Packing', 'packed' => 'Packed', 'rider_assigned' => 'Rider Assigned', 'picked_up' => 'On the way', 'delivered' => 'Delivered', 'cancelled' => 'Cancelled'] as $key => $label)
                <button wire:click="$set('appStatus', '{{ $key }}')" type="button"
                        class="rounded-full px-3 py-1 text-xs font-medium {{ $appStatus === $key ? 'bg-violet-700 text-white' : 'border border-zinc-200 bg-zinc-50 text-zinc-700 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300' }}">
                    {{ $label }}
                </button>
            @endforeach
        </div>

        <div class="divide-y divide-zinc-100 dark:divide-zinc-800">
            @forelse ($this->appOrders as $ao)
                <div wire:key="seller-ao-{{ $ao->id }}" class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 py-3">
                    <div class="space-y-1 text-xs">
                        <div class="flex items-center gap-2">
                            <span class="font-bold text-zinc-900 dark:text-white">{{ $ao->order_number }}</span>
                            <span class="rounded-full bg-violet-100 px-2 py-0.5 text-[11px] font-semibold text-violet-800 dark:bg-violet-900/40 dark:text-violet-300">{{ $this->appStatusLabel($ao->status) }}</span>
                            <span class="text-zinc-500">₹{{ number_format($ao->grand_total / 100, 2) }} · {{ strtoupper($ao->payment_method) }} ({{ $ao->payment_status }})</span>
                        </div>
                        <div class="text-zinc-600 dark:text-zinc-400">
                            {{ $ao->address_snapshot['receiverName'] ?? $ao->user?->name ?? 'Customer' }} ({{ $ao->address_snapshot['receiverPhone'] ?? $ao->user?->phone }})
                            @if (!empty($ao->address_snapshot['area']))
                                — {{ $ao->address_snapshot['houseDetails'] ?? '' }}, {{ $ao->address_snapshot['area'] ?? '' }}
                            @endif
                        </div>
                        <div class="text-zinc-500">
                            @foreach ($ao->items as $it)
                                <span class="mr-2">{{ $it->qty }}× {{ $it->product_snapshot['name'] ?? 'Item' }} ({{ $it->variant_snapshot['label'] ?? '' }})</span>
                            @endforeach
                        </div>
                    </div>
                    <div class="shrink-0">
                        @if ($next = $this->nextAppStatus($ao->status))
                            <button wire:click="advanceAppOrder('{{ $ao->id }}')" type="button"
                                    class="rounded-lg bg-violet-700 px-3 py-2 text-xs font-semibold text-white hover:bg-violet-800">
                                Move to {{ $this->appStatusLabel($next) }}
                            </button>
                        @endif
                    </div>
                </div>
            @empty
                <p class="py-4 text-center text-xs text-zinc-500">No quick-commerce orders in this status.</p>
            @endforelse
        </div>
    </div>
</div>

