<?php

use App\Models\Store;
use App\Stores\Access\SellerAccessResolver;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.seller')] #[Title('Stores')] class extends Component {
    public function selectStore(string $id): void
    {
        abort_unless(app(SellerAccessResolver::class)->select(auth()->user(), session()->driver(), $id), 404);
        $this->redirectRoute('seller.products.index', navigate: true);
    }

    /** @return Collection<int, Store> */
    #[Computed]
    public function stores(): Collection
    {
        return Store::query()->with('merchant')->orderBy('name')->orderBy('id')->get();
    }
}; ?>

<div class="max-w-4xl space-y-6">
    @include('partials.seller-plan-limit')
    <div class="flex items-center justify-between gap-4">
        <h1 class="text-2xl font-bold">Stores</h1>
        <div class="flex gap-2">
            <flux:button :href="route('seller.riders')" wire:navigate>Your riders</flux:button>
            <flux:button variant="primary" :href="route('seller.stores.create')" wire:navigate>Add store</flux:button>
        </div>
    </div>

    @if (session('store_status'))
        <p role="status">{{ session('store_status') }}</p>
    @endif

    <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
        @forelse ($this->stores as $store)
            <li class="flex items-center justify-between gap-4 py-4">
                <div>
                    <p class="font-semibold">{{ $store->name }}</p>
                    <p class="text-sm text-zinc-500">
                        {{ $store->city }} &middot; {{ $store->archived_at ? 'Archived' : ($store->isOpenAt(now()) ? 'Open' : 'Closed') }}
                    </p>
                </div>
                @unless ($store->archived_at)
                    <flux:button wire:click="selectStore('{{ $store->id }}')">Manage inventory</flux:button>
                    <flux:button :href="route('seller.stores.staff', $store->id)" wire:navigate>Staff</flux:button>
                    <flux:button :href="route('seller.stores.edit', $store->id)" wire:navigate>Edit</flux:button>
                @endunless
            </li>
        @empty
            <li class="py-4 text-zinc-500">No stores yet.</li>
        @endforelse
    </ul>
</div>
