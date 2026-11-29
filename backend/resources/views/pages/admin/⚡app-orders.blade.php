<?php

namespace App\Livewire\Admin;

use App\Models\CustomerOrder;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.admin')] #[Title('Sprynt App Orders')] class extends Component
{
    use WithPagination;

    public string $status = 'all';

    private const FLOW = ['placed', 'accepted', 'picking', 'packed', 'rider_assigned', 'picked_up', 'arriving', 'delivered'];

    private const LABELS = [
        'placed' => 'Order placed',
        'accepted' => 'Accepted by store',
        'picking' => 'Packing your order',
        'packed' => 'Packed & ready',
        'rider_assigned' => 'Rider assigned',
        'picked_up' => 'Out for delivery',
        'arriving' => 'Arriving soon',
        'delivered' => 'Delivered',
    ];

    public function boot(): void
    {
        Gate::authorize(AdminPermissions::ORDERS_VIEW);
    }

    public function nextStatus(string $current): ?string
    {
        $idx = array_search($current, self::FLOW, true);
        if ($idx === false || $idx + 1 >= count(self::FLOW)) {
            return null;
        }

        return self::FLOW[$idx + 1];
    }

    public function advanceStatus(string $orderId): void
    {
        Gate::authorize(AdminPermissions::ORDERS_VIEW);

        $order = CustomerOrder::query()->find($orderId);
        if (! $order) {
            return;
        }

        $next = $this->nextStatus($order->status);
        if (! $next) {
            return;
        }

        $timeline = $order->timeline ?? [];
        $timeline[] = [
            'status' => $next,
            'label' => self::LABELS[$next] ?? ucfirst($next),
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
    public function orders()
    {
        return CustomerOrder::query()
            ->with(['user', 'items', 'transactions'])
            ->when($this->status !== 'all', fn ($q) => $q->where('status', $this->status))
            ->orderByDesc('created_at')
            ->paginate(20);
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Sprynt App Orders</h1>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                Quick-commerce orders placed from the Sprynt mobile app (`customer_orders`).
            </p>
        </div>
        <a href="{{ route('admin.orders.index') }}" class="inline-flex items-center rounded-lg border border-zinc-200 bg-white px-3 py-2 text-xs font-medium text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200">
            ← Back to Legacy Orders
        </a>
    </div>

    <div class="flex flex-wrap gap-2">
        @foreach (['all' => 'All', 'placed' => 'Placed', 'accepted' => 'Accepted', 'picking' => 'Picking', 'packed' => 'Packed', 'rider_assigned' => 'Rider Assigned', 'picked_up' => 'Picked Up', 'arriving' => 'Arriving', 'delivered' => 'Delivered', 'cancelled' => 'Cancelled'] as $key => $label)
            <button wire:click="$set('status', '{{ $key }}')" class="rounded-lg px-3 py-1.5 text-xs font-medium {{ $status === $key ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'bg-white text-zinc-600 border border-zinc-200 dark:bg-zinc-900 dark:text-zinc-300 dark:border-zinc-700' }}">
                {{ $label }}
            </button>
        @endforeach
    </div>

    <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-zinc-200 dark:divide-zinc-800 text-sm">
                <thead class="bg-zinc-50 dark:bg-zinc-800/50 text-xs uppercase text-zinc-500">
                    <tr>
                        <th class="px-4 py-3 text-left">Order</th>
                        <th class="px-4 py-3 text-left">Customer & Address</th>
                        <th class="px-4 py-3 text-left">Items</th>
                        <th class="px-4 py-3 text-left">Payment & Tx</th>
                        <th class="px-4 py-3 text-left">Status</th>
                        <th class="px-4 py-3 text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($this->orders as $order)
                        <tr wire:key="app-order-{{ $order->id }}" class="align-top">
                            <td class="px-4 py-3">
                                <div class="font-semibold text-zinc-900 dark:text-white">{{ $order->order_number }}</div>
                                <div class="text-[11px] font-mono text-zinc-400">{{ $order->id }}</div>
                                <div class="text-xs text-zinc-500 mt-1">{{ $order->created_at?->timezone('Asia/Kolkata')->format('d M Y, h:i A') }}</div>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <div class="font-medium text-zinc-900 dark:text-white">{{ $order->address_snapshot['receiverName'] ?? $order->user?->name ?? 'Customer' }}</div>
                                <div class="text-zinc-500">{{ $order->address_snapshot['receiverPhone'] ?? $order->user?->phone }}</div>
                                <div class="text-zinc-500 mt-1 max-w-xs">
                                    {{ $order->address_snapshot['houseDetails'] ?? '' }}, {{ $order->address_snapshot['area'] ?? '' }}, {{ $order->address_snapshot['city'] ?? '' }}
                                </div>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <div class="font-semibold text-zinc-900 dark:text-white mb-1">₹{{ number_format($order->grand_total / 100, 2) }} ({{ $order->item_count }} items)</div>
                                @foreach ($order->items as $item)
                                    <div class="text-zinc-600 dark:text-zinc-300">{{ $item->qty }}× {{ $item->product_snapshot['name'] ?? 'Item' }} ({{ $item->variant_snapshot['label'] ?? '' }})</div>
                                @endforeach
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <div class="uppercase font-semibold text-zinc-900 dark:text-white">{{ $order->payment_method }} · {{ $order->payment_status }}</div>
                                @foreach ($order->transactions as $tx)
                                    <div class="text-[11px] text-zinc-500 mt-0.5">{{ $tx->type }} ({{ $tx->status }}) — ₹{{ number_format($tx->amount / 100, 2) }}</div>
                                @endforeach
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium bg-indigo-50 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300">
                                    {{ $order->status }}
                                </span>
                                @if ($order->delivery_otp)
                                    <div class="text-[11px] text-zinc-400 mt-1">OTP: {{ $order->delivery_otp }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">
                                @if ($next = $this->nextStatus($order->status))
                                    <button wire:click="advanceStatus('{{ $order->id }}')" class="rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900">
                                        Move to {{ $next }}
                                    </button>
                                @else
                                    <span class="text-xs text-zinc-400">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-10 text-center text-sm text-zinc-500">No app orders yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="border-t border-zinc-100 px-4 py-3 dark:border-zinc-800">
            {{ $this->orders->links() }}
        </div>
    </div>
</div>
