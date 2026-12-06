<?php

use App\Models\Store;
use App\Stores\Enums\DeliveryMode;
use App\Stores\Services\OpeningHours;
use App\Stores\Services\StoreProvisioning;
use App\Stores\Services\StoreSettings;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.seller')] #[Title('Store Settings')] class extends Component {
    #[Locked]
    public ?string $storeId = null;

    public array $form = [
        'name' => '', 'address_line1' => '', 'address_line2' => '', 'city' => '', 'state' => '', 'postal_code' => '',
        'lat' => '', 'lng' => '', 'delivery_radius_m' => '', 'avg_prep_minutes' => '',
        'delivery_mode' => 'platform_pool', 'min_order_paise' => 0, 'is_open' => false, 'hours' => [],
    ];

    public function mount(?string $storeId = null): void
    {
        Gate::authorize('create', Store::class);
        $this->storeId = $storeId;
        if ($storeId === null) {
            return;
        }

        $store = $this->editableStore();
        $this->form = array_replace($this->form, $store->only(array_keys($this->form)));
        $this->form['delivery_mode'] = $store->delivery_mode->value;
        foreach ($store->opening_hours as $day => $intervals) {
            $this->form['hours'][$day] = implode(', ', array_map(
                fn (array $interval): string => $interval['opens_at'].'-'.$interval['closes_at'], $intervals,
            ));
        }
    }

    public function save(StoreProvisioning $provisioning): void
    {
        Gate::authorize('create', Store::class);
        $settings = StoreSettings::ownerFields($this->form);

        if ($this->storeId === null) {
            $provisioning->create(auth('web')->user()->sellerProfile, $settings);
        } else {
            $this->editableStore()->update($settings);
        }

        session()->flash('store_status', 'Store saved.');
        $this->redirectRoute('seller.stores.index', navigate: true);
    }

    public function archive(): void
    {
        abort_if($this->storeId === null, 404);
        $this->editableStore()->forceFill(['is_open' => false, 'archived_at' => now()])->save();
        session()->flash('store_status', 'Store archived.');
        $this->redirectRoute('seller.stores.index', navigate: true);
    }

    private function editableStore(): Store
    {
        $store = Store::query()->findOrFail($this->storeId);
        Gate::authorize('update', $store);

        return $store;
    }
}; ?>

<div class="max-w-3xl space-y-6">
    @include('partials.seller-plan-limit')
    <div class="flex items-center justify-between gap-4">
        <h1 class="text-2xl font-bold">{{ $storeId ? 'Edit store' : 'Add store' }}</h1>
        <flux:button :href="route('seller.stores.index')" wire:navigate>All stores</flux:button>
    </div>

    <form wire:submit="save" class="space-y-6">
        <div class="grid gap-4 sm:grid-cols-2">
            @foreach ([
                'name' => 'Store name', 'address_line1' => 'Address line 1', 'address_line2' => 'Address line 2 (optional)',
                'city' => 'City', 'state' => 'State', 'postal_code' => 'PIN code', 'lat' => 'Latitude', 'lng' => 'Longitude',
                'delivery_radius_m' => 'Delivery radius (metres)', 'avg_prep_minutes' => 'Average prep time (minutes)',
                'min_order_paise' => 'Minimum order (paise)',
            ] as $field => $label)
                <flux:input wire:model="form.{{ $field }}" :label="$label" />
            @endforeach
            <flux:select wire:model="form.delivery_mode" label="Delivery mode">
                @foreach (DeliveryMode::cases() as $mode)
                    <flux:select.option :value="$mode->value">{{ $mode->label() }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        <fieldset class="space-y-3">
            <legend class="font-semibold">Opening hours (India time)</legend>
            <p class="text-sm text-zinc-500">Use 24-hour times such as 09:00-13:00, 17:00-01:00. Leave a day blank if closed.</p>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (OpeningHours::DAYS as $day)
                    <flux:input wire:model="form.hours.{{ $day }}" :label="ucfirst($day)" placeholder="09:00-22:00" />
                @endforeach
            </div>
        </fieldset>

        <flux:checkbox wire:model="form.is_open" label="Accept orders during opening hours" />
        <flux:error name="form.is_open" />
        <div class="flex gap-3">
            <flux:button variant="primary" type="submit">Save store</flux:button>
            @if ($storeId)
                <flux:button type="button" wire:click="archive" wire:confirm="Archive this store?">Archive store</flux:button>
            @endif
        </div>
    </form>
</div>
