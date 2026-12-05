<?php

use App\Models\CustomerOrder;
use App\Models\Rider;
use App\Models\Store;
use App\Orders\Services\AppOrderAdminActions;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use App\Stores\Tenancy\MerchantScope;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admin -> Orders: every order placed in the customer app, with quick actions to move one along or send a rider.
 * Cancelling and refunds are on the order's own page.
 */
new #[Layout('layouts.admin')] #[Title('Orders')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $status = 'all';

    #[Url]
    public string $search = '';

    #[Url]
    public string $storeId = '';

    #[Url]
    public string $merchantId = '';

    /** @var array<string, string> */
    public array $dispatchSelection = [];

    public function boot(): void
    {
        Gate::authorize(AdminPermissions::ORDERS_VIEW);
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['storeId', 'merchantId'], true)) {
            $this->resetPage();
        }
    }

    #[Computed]
    public function stores()
    {
        return Store::withoutGlobalScope(MerchantScope::class)->with('merchant')->orderBy('name')->get();
    }

    public function nextStatus(string $current): ?string
    {
        return AppOrderAdminActions::nextStatus($current);
    }

    public function advanceStatus(string $orderId, string $expectedStatus): void
    {
        Gate::authorize(AdminPermissions::ORDERS_MANAGE);
        $order = CustomerOrder::query()->findOrFail($orderId);

        try {
            $order = app(AppOrderAdminActions::class)->advance($order, $expectedStatus);
        } catch (DomainException $e) {
            session()->flash('order_error', $order->order_number.': '.$e->getMessage());

            return;
        }
        AdminActivityLogger::log('app_orders.status_advanced', $order, ['status' => $order->status]);
    }

    public function assignDelivery(string $orderId): void
    {
        Gate::authorize(AdminPermissions::ORDERS_MANAGE);
        $order = CustomerOrder::query()->findOrFail($orderId);

        try {
            app(AppOrderAdminActions::class)->assignDelivery($order, (string) ($this->dispatchSelection[$orderId] ?? ''));
        } catch (DomainException $e) {
            session()->flash('order_error', $order->order_number.': '.$e->getMessage());

            return;
        }
        AdminActivityLogger::log('app_orders.delivery_assigned', $order, ['choice' => $this->dispatchSelection[$orderId] ?? '']);
    }

    #[Computed]
    public function availableRiders()
    {
        return Rider::query()->where('is_active', true)->orderByDesc('is_online')->orderBy('name')->get();
    }

    #[Computed]
    public function orders()
    {
        $term = trim($this->search);

        return CustomerOrder::query()
            ->with(['user', 'items', 'transactions', 'delivery.rider'])
            ->when($this->storeId !== '', fn ($q) => $q->where('store_id', $this->storeId))
            ->when($this->merchantId !== '', fn ($q) => $q->where('merchant_id', $this->merchantId))
            ->when($this->status !== 'all', fn ($q) => $q->where('status', $this->status))
            ->when($term !== '', function ($q) use ($term) {
                $q->where(function ($sub) use ($term) {
                    $sub->where('order_number', 'like', "%{$term}%")
                        ->orWhere('id', 'like', "%{$term}%")
                        ->orWhereHas('user', fn ($u) => $u->where('phone', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"));
                });
            })
            ->orderByDesc('created_at')
            ->paginate(20);
    }
};
?>

<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Orders</h1>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                Orders placed in the {{ brand_name() }} app. Open one to cancel it or refund items.
            </p>
        </div>
        <div class="flex items-center gap-3">
            <input wire:model.live.debounce.300ms="search" type="search" placeholder="Search order # or phone..." class="rounded-lg border border-zinc-200 bg-white px-3 py-2 text-xs text-zinc-800 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200" />
        </div>
    </div>

    <div class="grid max-w-xl gap-3 sm:grid-cols-2">
        <flux:select wire:model.live="merchantId" label="Merchant">
            <flux:select.option value="">All merchants</flux:select.option>
            @foreach ($this->stores->unique('merchant_id') as $store)
                <flux:select.option :value="$store->merchant_id">{{ $store->merchant->store_name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="storeId" label="Store">
            <flux:select.option value="">All stores</flux:select.option>
            @foreach ($this->stores as $store)
                <flux:select.option :value="$store->id">{{ $store->name }} ({{ $store->city }})</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    @if (session('order_error'))
        <p class="rounded-lg bg-red-50 p-3 text-xs font-semibold text-red-700 dark:bg-red-950/40 dark:text-red-300" data-test="order-error">{{ session('order_error') }}</p>
    @endif

    <div class="flex flex-wrap gap-2">
        @foreach (['all' => 'All', 'placed' => 'Placed', 'accepted' => 'Accepted', 'picking' => 'Picking', 'packed' => 'Packed', 'rider_assigned' => 'Rider Assigned', 'picked_up' => 'Picked Up', 'arriving' => 'Arriving', 'delivered' => 'Delivered', 'cancelled' => 'Cancelled', 'refunded' => 'Refunded'] as $key => $label)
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
                                <a href="{{ route('admin.orders.show', $order) }}" wire:navigate class="font-semibold text-zinc-900 hover:text-emerald-600 dark:text-white dark:hover:text-emerald-400" data-test="order-link">{{ $order->order_number }}</a>
                                <div class="text-[11px] font-mono text-zinc-400">{{ $order->id }}</div>
                                <div class="text-xs text-zinc-500 mt-1">{{ $order->created_at?->timezone('Asia/Kolkata')->format('d M Y, h:i A') }}</div>
                                <div class="text-xs text-zinc-500">{{ $order->store_snapshot['name'] }}</div>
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
                                    {{ str_replace('_', ' ', $order->status) }}
                                </span>
                                @if ($order->delivery_otp)
                                    <div class="text-[11px] text-zinc-400 mt-1">OTP: {{ $order->delivery_otp }}</div>
                                @endif
                                @if ($order->delivery)
                                    <div class="text-[11px] text-zinc-600 dark:text-zinc-300 mt-1">
                                        @if ($order->delivery->provider === 'shadowfax')
                                            Shadowfax ({{ $order->delivery->external_tracking_id }})
                                        @elseif ($order->delivery->rider)
                                            Rider: {{ $order->delivery->rider->name }}
                                        @endif
                                    </div>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right space-y-2">
                                @can('orders.manage')
                                @if ($next = $this->nextStatus($order->status))
                                    <button wire:click="advanceStatus('{{ $order->id }}', '{{ $order->status }}')" class="rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900">
                                        Move to {{ str_replace('_', ' ', $next) }}
                                    </button>
                                @endif
                                @if (! in_array($order->status, ['delivered', 'cancelled', 'refunded'], true))
                                    <div class="flex items-center justify-end gap-1.5">
                                        <select wire:model="dispatchSelection.{{ $order->id }}" class="rounded-lg border border-zinc-200 bg-white px-2 py-1 text-xs text-zinc-800 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200">
                                            <option value="">Assign rider...</option>
                                            @foreach ($this->availableRiders as $r)
                                                @if (app(\App\Delivery\Services\RiderEligibility::class)->allows($r, $order))
                                                    <option value="rider:{{ $r->id }}">{{ $r->name }} ({{ $r->is_online ? 'Online' : 'Offline' }})</option>
                                                @endif
                                            @endforeach
                                            @if ($order->delivery_mode === 'shadowfax')
                                                <option value="shadowfax">Shadowfax Hyperlocal</option>
                                            @endif
                                        </select>
                                        <button wire:click="assignDelivery('{{ $order->id }}')" type="button" class="rounded-lg bg-indigo-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-indigo-500">
                                            Assign
                                        </button>
                                    </div>
                                @endif
                                @endcan
                                <a href="{{ route('admin.orders.show', $order) }}" wire:navigate class="block text-xs font-semibold text-emerald-600 hover:underline dark:text-emerald-400">Open &rarr;</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-10 text-center text-sm text-zinc-500">No orders yet.</td>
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
