<?php

use App\Models\Store;
use App\Models\StoreStaff;
use App\Stores\Enums\StorePermission;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Services\StoreStaffService;
use App\Stores\Tenancy\MerchantContext;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/** The owner adds managers and pickers to one of their stores by mobile number, changes roles and removes them. */
new #[Layout('layouts.seller')] #[Title('Store staff')] class extends Component {
    #[Locked]
    public string $storeId = '';

    public string $phone = '';

    public string $role = 'picker';

    public ?string $message = null;

    public function mount(string $storeId): void
    {
        $this->storeId = $storeId;
        $this->store();
    }

    /** The owner's own active store (the merchant scope hides other merchants' stores). */
    public function store(): Store
    {
        abort_unless(MerchantContext::access(request())?->can(StorePermission::ManageStaff) === true, 403);

        return Store::query()->whereNull('archived_at')->findOrFail($this->storeId);
    }

    /** @return Collection<int, StoreStaff> */
    #[Computed]
    public function members(): Collection
    {
        return app(StoreStaffService::class)->members($this->store());
    }

    public function add(): void
    {
        $this->validate([
            'phone' => ['required', 'regex:/^[6-9]\d{9}$/'],
            'role' => ['required', Rule::in(['manager', 'picker'])],
        ], ['phone.regex' => 'Enter a 10-digit mobile number.']);

        $member = app(StoreStaffService::class)->grant($this->store(), $this->phone, StoreStaffRole::from($this->role));
        $this->message = ($member->user?->name ?: $member->user?->phone).' is now a '.strtolower($member->role->label()).'.';
        $this->reset('phone');
        unset($this->members);
    }

    public function remove(int $userId): void
    {
        $removed = app(StoreStaffService::class)->revoke($this->store(), $userId);
        $this->message = $removed ? 'Removed. They lose access straight away.' : 'Staff member not found.';
        unset($this->members);
    }
}; ?>

<div class="max-w-3xl space-y-6">
    @include('partials.seller-plan-limit')
    <div>
        <h1 class="text-2xl font-bold">Staff &middot; {{ $this->store()->name }}</h1>
        <p class="mt-1 text-sm text-zinc-500">Managers run products, stock and orders. Pickers see the order queue and pick and pack. Ask them to sign in to the app once with their mobile number first.</p>
    </div>

    @if ($message)
        <p role="status" class="rounded-lg bg-zinc-100 px-4 py-3 text-sm dark:bg-zinc-800">{{ $message }}</p>
    @endif

    <form wire:submit="add" class="flex flex-wrap items-end gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
        <flux:input wire:model="phone" label="Mobile number" inputmode="numeric" maxlength="10" class="max-w-48" />
        <flux:select wire:model="role" label="Role" class="max-w-40">
            <flux:select.option value="picker">Picker</flux:select.option>
            <flux:select.option value="manager">Manager</flux:select.option>
        </flux:select>
        <flux:button type="submit" variant="primary">Add</flux:button>
    </form>

    <ul class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 bg-white dark:divide-zinc-700 dark:border-zinc-700 dark:bg-zinc-900">
        @forelse ($this->members as $member)
            <li wire:key="member-{{ $member->user_id }}" class="flex items-center justify-between gap-4 p-4">
                <div>
                    <p class="font-semibold">{{ $member->user?->name ?: 'No name yet' }}</p>
                    <p class="text-sm text-zinc-500">{{ $member->user?->phone }} &middot; {{ $member->role->label() }}</p>
                </div>
                @if ($member->role !== StoreStaffRole::Owner)
                    <flux:button size="sm" variant="danger" wire:click="remove({{ $member->user_id }})" wire:confirm="Remove this person from the store?">Remove</flux:button>
                @endif
            </li>
        @empty
            <li class="p-4 text-zinc-500">No staff yet.</li>
        @endforelse
    </ul>
</div>
