<?php

use App\Delivery\Services\MerchantRiderService;
use App\Models\Rider;
use App\Stores\Enums\StorePermission;
use App\Stores\Tenancy\MerchantContext;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** The owner's own riders, shared by all their stores. They deliver orders from stores set to "Own riders". */
new #[Layout('layouts.seller')] #[Title('Riders')] class extends Component {
    public string $phone = '';

    public ?string $message = null;

    public function mount(): void
    {
        $this->authorizeOwner();
    }

    private function authorizeOwner(): void
    {
        abort_unless(MerchantContext::access(request())?->can(StorePermission::ManageRiders) === true, 403);
    }

    /** @return Collection<int, Rider> */
    #[Computed]
    public function riders(): Collection
    {
        return app(MerchantRiderService::class)->riders(MerchantContext::merchant());
    }

    public function add(): void
    {
        $this->authorizeOwner();
        $this->validate(['phone' => ['required', 'regex:/^[6-9]\d{9}$/']], ['phone.regex' => 'Enter a 10-digit mobile number.']);
        $rider = app(MerchantRiderService::class)->add(MerchantContext::merchant(), $this->phone);
        $this->message = "{$rider->name} now delivers your own-rider orders.";
        $this->reset('phone');
        unset($this->riders);
    }

    public function deactivate(int $riderId): void
    {
        $this->authorizeOwner();
        $done = app(MerchantRiderService::class)->deactivate(MerchantContext::merchant(), $riderId);
        $this->message = $done ? 'Stopped. They see no more jobs.' : 'Rider not found.';
        unset($this->riders);
    }
}; ?>

<div class="max-w-3xl space-y-6">
    @include('partials.seller-plan-limit')
    <div>
        <h1 class="text-2xl font-bold">Your riders</h1>
        <p class="mt-1 text-sm text-zinc-500">They deliver orders from your stores set to "Own riders", across all your stores. Ask them to sign in to the rider app once with their mobile number first.</p>
    </div>

    @if ($message)
        <p role="status" class="rounded-lg bg-zinc-100 px-4 py-3 text-sm dark:bg-zinc-800">{{ $message }}</p>
    @endif

    <form wire:submit="add" class="flex flex-wrap items-end gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
        <flux:input wire:model="phone" label="Mobile number" inputmode="numeric" maxlength="10" class="max-w-48" />
        <flux:button type="submit" variant="primary">Add rider</flux:button>
    </form>

    <ul class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 bg-white dark:divide-zinc-700 dark:border-zinc-700 dark:bg-zinc-900">
        @forelse ($this->riders as $rider)
            <li wire:key="rider-{{ $rider->id }}" class="flex items-center justify-between gap-4 p-4">
                <div>
                    <p class="font-semibold">{{ $rider->name }}</p>
                    <p class="text-sm text-zinc-500">{{ $rider->phone }} &middot; {{ $rider->is_active ? ($rider->is_online ? 'Online' : 'Offline') : 'Stopped' }}</p>
                </div>
                @if ($rider->is_active)
                    <flux:button size="sm" variant="danger" wire:click="deactivate({{ $rider->id }})" wire:confirm="Stop this rider? They see no more jobs.">Stop</flux:button>
                @endif
            </li>
        @empty
            <li class="p-4 text-zinc-500">No riders yet.</li>
        @endforelse
    </ul>
</div>
