<?php

use App\Stores\Access\SellerAccessResolver;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.seller')] #[Title('Choose a store')] class extends Component {
    /** @return list<array{id: string, name: string, city: string|null, role: string}> */
    #[Computed]
    public function stores(): array
    {
        return app(SellerAccessResolver::class)->stores(auth()->user())->map(fn (array $entry) => [
            'id' => $entry['store']->id,
            'name' => $entry['store']->name,
            'city' => $entry['store']->city,
            'role' => $entry['role']->label(),
        ])->all();
    }
}; ?>

<div class="max-w-2xl space-y-6">
    <div>
        <h1 class="text-2xl font-bold">Choose a store</h1>
        <p class="mt-1 text-sm text-zinc-500">Pick the store you're working in. You can switch any time from the menu.</p>
    </div>

    <ul class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 bg-white dark:divide-zinc-700 dark:border-zinc-700 dark:bg-zinc-900">
        @forelse ($this->stores as $store)
            <li class="flex items-center justify-between gap-4 p-4">
                <div>
                    <p class="font-semibold">{{ $store['name'] }}</p>
                    <p class="text-sm text-zinc-500">{{ $store['city'] }} &middot; {{ $store['role'] }}</p>
                </div>
                <form method="POST" action="{{ route('seller.stores.select', $store['id']) }}">
                    @csrf
                    <flux:button type="submit" variant="primary">Work here</flux:button>
                </form>
            </li>
        @empty
            <li class="p-4 text-zinc-500">You don't have a store to work in yet.</li>
        @endforelse
    </ul>
</div>
