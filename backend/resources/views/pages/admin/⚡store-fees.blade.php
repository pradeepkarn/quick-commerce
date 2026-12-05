<?php

use App\Models\Store;
use App\Services\AdminActivityLogger;
use App\Stores\Services\StoreSettings;
use App\Stores\Tenancy\MerchantScope;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin')] #[Title('Store Fees')] class extends Component {
    #[Locked]
    public string $storeId;

    #[Locked]
    public string $storeName;

    public array $fees = [];

    public function mount(string $storeId): void
    {
        $this->storeId = $storeId;
        $store = $this->authorizedStore();
        $this->storeName = $store->name;
        $this->fees = $store->only(array_keys(StoreSettings::feeDefaults()));
    }

    public function save(): void
    {
        $store = $this->authorizedStore();
        $fees = array_map(fn ($value) => $value === '' ? null : $value, $this->fees);
        $changes = StoreSettings::feeFields($fees);
        DB::transaction(function () use ($store, $changes): void {
            $store->forceFill($changes)->save();
            AdminActivityLogger::log('store.fees.updated', $store, $changes);
        });
        session()->flash('store_status', 'Store fees saved.');
        $this->redirectRoute(auth('admin')->user()?->can(AdminPermissions::SELLERS_VIEW) ? 'admin.stores.index' : 'admin.dashboard', navigate: true);
    }

    private function authorizedStore(): Store
    {
        abort_unless(auth('admin')->user()?->can(AdminPermissions::STORES_FEES_MANAGE), 403);

        return Store::withoutGlobalScope(MerchantScope::class)->findOrFail($this->storeId);
    }
}; ?>

<div class="max-w-2xl space-y-6">
    <h1 class="text-2xl font-bold">{{ $storeName }} fees</h1>
    <p class="text-sm text-zinc-500">Use amounts in paise. Leave a threshold blank to disable that rule.</p>

    <form wire:submit="save" class="space-y-4">
        @foreach ([
            'delivery_fee_paise' => 'Delivery fee',
            'free_delivery_from_paise' => 'Free delivery from',
            'small_cart_fee_paise' => 'Small-cart fee',
            'small_cart_below_paise' => 'Charge small-cart fee below',
            'handling_fee_paise' => 'Handling fee',
        ] as $field => $label)
            <flux:input wire:model="fees.{{ $field }}" :label="$label" type="number" min="0" />
        @endforeach

        <flux:button variant="primary" type="submit">Save fees</flux:button>
    </form>
</div>
