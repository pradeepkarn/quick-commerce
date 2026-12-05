<?php

use App\Models\Store;
use App\Stores\Tenancy\MerchantScope;
use App\Support\AdminPermissions;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.admin')] #[Title('Stores')] class extends Component {
    use WithPagination;

    /** @return LengthAwarePaginator<int, Store> */
    #[Computed]
    public function stores(): LengthAwarePaginator
    {
        abort_unless(auth('admin')->user()?->can(AdminPermissions::SELLERS_VIEW), 403);

        return Store::withoutGlobalScope(MerchantScope::class)
            ->with('merchant')->orderBy('name')->orderBy('id')->paginate(25);
    }
}; ?>

<div class="max-w-5xl space-y-6">
    <h1 class="text-2xl font-bold">Stores</h1>

    @if (session('store_status'))
        <p role="status">{{ session('store_status') }}</p>
    @endif

    <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
        @forelse ($this->stores as $store)
            <li class="flex flex-wrap items-center justify-between gap-4 py-4">
                <div>
                    <p class="font-semibold">{{ $store->name }}</p>
                    <p class="text-sm text-zinc-500">{{ $store->city }} &middot; {{ $store->archived_at ? 'Archived' : ($store->isOpenAt(now()) ? 'Open' : 'Closed') }}</p>
                    <a class="text-sm underline" href="{{ route('admin.sellers.show', $store->merchant_id) }}" wire:navigate>{{ $store->merchant->store_name }}</a>
                </div>
                @can(App\Support\AdminPermissions::STORES_FEES_MANAGE)
                    <flux:button :href="route('admin.stores.fees', $store->id)" wire:navigate>Edit fees</flux:button>
                @endcan
            </li>
        @empty
            <li class="py-4 text-zinc-500">No stores yet.</li>
        @endforelse
    </ul>

    {{ $this->stores->links() }}
</div>
