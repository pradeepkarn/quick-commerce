<?php

use App\Models\CustomerOrder;
use App\Orders\Exceptions\OrderTransitionException;
use App\Orders\Services\OrderStateMachine;
use App\Orders\Services\SellerOrderService;
use App\Stores\Enums\StorePermission;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Tenancy\MerchantContext;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/** The selected store's order queue, with the same rules as the seller app: pickers pick and pack, owners and managers also accept. */
new #[Layout('layouts.seller')] #[Title('Orders')] class extends Component {
    #[Url]
    public string $status = 'active';

    public ?string $message = null;

    public function mount(): void
    {
        // An owner with several stores picks one first
        if (MerchantContext::access(request())?->store === null) {
            $this->redirectRoute('seller.stores.choose', navigate: true);
        }
    }

    /** @return Collection<int, CustomerOrder> */
    #[Computed]
    public function orders(): Collection
    {
        $access = MerchantContext::access(request());
        if ($access?->store === null) {
            return collect();
        }

        return app(SellerOrderService::class)->orders($access->merchant->id, $access->store->id, $this->status === 'active' ? 'all' : $this->status)
            ->when($this->status === 'active', fn (Collection $list) => $list->filter(fn (CustomerOrder $o) => in_array($o->status, ['placed', 'accepted', 'picking', 'packed'], true)))
            ->values();
    }

    #[Computed]
    public function canAccept(): bool
    {
        return MerchantContext::access(request())?->can(StorePermission::AcceptOrders) === true;
    }

    #[Computed]
    public function isPicker(): bool
    {
        return MerchantContext::access(request())?->role === StoreStaffRole::Picker;
    }

    #[Computed]
    public function storeName(): string
    {
        return (string) MerchantContext::access(request())?->store?->name;
    }

    public function advance(string $id): void
    {
        $access = MerchantContext::access(request());
        abort_unless($access?->can(StorePermission::FulfilOrders) === true, 403);

        try {
            $order = app(SellerOrderService::class)->advanceOrder($access->merchant->id, $access->store->id, $id, $this->canAccept);
            $this->message = $order ? "Order {$order->order_number} is now ".strtolower(OrderStateMachine::label((string) $order->status)).'.' : 'Order not found.';
        } catch (OrderTransitionException $e) {
            $this->message = $e->getMessage();
        }
        unset($this->orders);
    }

    public function nextFor(CustomerOrder $order): ?string
    {
        if ($order->status === 'placed' && ($order->payment_method !== 'cod' || ! $this->canAccept)) {
            return null;
        }
        $next = OrderStateMachine::nextForActor((string) $order->status, OrderStateMachine::ACTOR_SELLER);

        return $next ? OrderStateMachine::label($next) : null;
    }
}; ?>

<div class="max-w-5xl space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold">Orders</h1>
            <p class="text-sm text-zinc-500">{{ $this->storeName }}</p>
        </div>
        <flux:select wire:model.live="status" class="max-w-48" aria-label="Show orders">
            <flux:select.option value="active">To do</flux:select.option>
            <flux:select.option value="all">All orders</flux:select.option>
            <flux:select.option value="delivered">Delivered</flux:select.option>
            <flux:select.option value="cancelled">Cancelled</flux:select.option>
        </flux:select>
    </div>

    @if ($message)
        <p role="status" class="rounded-lg bg-zinc-100 px-4 py-3 text-sm dark:bg-zinc-800">{{ $message }}</p>
    @endif

    <ul class="space-y-3">
        @forelse ($this->orders as $order)
            <li wire:key="order-{{ $order->id }}" class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="font-semibold">{{ $order->order_number }} &middot; {{ OrderStateMachine::label((string) $order->status) }}</p>
                        <p class="text-sm text-zinc-500">
                            {{ $order->address_snapshot['receiverName'] ?? 'Customer' }}
                            @unless ($this->isPicker)
                                &middot; {{ $order->address_snapshot['receiverPhone'] ?? '' }}
                            @endunless
                            &middot; {{ strtoupper((string) $order->payment_method) }} &middot; ₹{{ number_format($order->grand_total / 100, 2) }}
                        </p>
                    </div>
                    @if ($label = $this->nextFor($order))
                        <flux:button size="sm" variant="primary" wire:click="advance('{{ $order->id }}')">Mark {{ strtolower($label) }}</flux:button>
                    @endif
                </div>
                <ul class="mt-3 text-sm text-zinc-600 dark:text-zinc-300">
                    @foreach ($order->items as $item)
                        <li>{{ $item->qty }} &times; {{ $item->product_snapshot['name'] ?? 'Item' }} {{ $item->variant_snapshot['label'] ?? '' }}</li>
                    @endforeach
                </ul>
            </li>
        @empty
            <li class="rounded-xl border border-dashed border-zinc-300 p-6 text-center text-zinc-500 dark:border-zinc-700">No orders here.</li>
        @endforelse
    </ul>
</div>
