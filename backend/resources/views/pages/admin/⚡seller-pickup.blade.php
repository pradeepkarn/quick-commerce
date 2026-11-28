<?php

use App\Models\SellerProfile;
use App\Sellers\Contracts\SellerPickupAddressLookupInterface;
use App\Sellers\DTOs\SellerPickupAddressDto;
use App\Services\AdminActivityLogger;
use App\Shipping\Contracts\CarrierManagerInterface;
use App\Shipping\Models\SellerShippingProfile;
use App\Shipping\Services\SellerWarehouseRegistry;
use App\Support\AdminPermissions;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * A seller's pickup address with the courier: whether it is registered on each courier account, registering it
 * (the only place a pickup address is created at the courier), every warehouse recorded for the seller, and the
 * addresses the courier itself has on file. The address is the seller's own (changed through business details).
 */
new #[Layout('layouts.admin')] #[Title('Seller Pickup Address')] class extends Component {
    public SellerProfile $sellerProfile;

    /** Contact phone sent to the courier with the address (blank: the seller's support or account phone) */
    public string $contactPhone = '';

    /** @var array<string, list<array<string, mixed>>> provider => addresses the courier has on file */
    public array $courierAddresses = [];

    public function mount(SellerProfile $sellerProfile): void
    {
        $this->authorize(AdminPermissions::SHIPPING_VIEW);
        $this->sellerProfile = $sellerProfile;
        $this->contactPhone = (string) ($this->address?->phone ?? '');
    }

    #[Computed]
    public function address(): ?SellerPickupAddressDto
    {
        return app(SellerPickupAddressLookupInterface::class)->getSellerPickupAddress((int) $this->sellerProfile->id);
    }

    /**
     * Courier accounts new packages are booked on, each with this address's warehouse there (null: not registered).
     *
     * @return array<string, SellerShippingProfile|null>
     */
    #[Computed]
    public function accounts(): array
    {
        $address = $this->address;
        $registry = app(SellerWarehouseRegistry::class);
        $rows = [];

        foreach (app(CarrierManagerInterface::class)->providersFor() as $provider) {
            $rows[$provider] = $address ? $registry->find($address, $provider) : null;
        }

        return $rows;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, SellerShippingProfile>
     */
    #[Computed]
    public function history()
    {
        return app(SellerWarehouseRegistry::class)->forSeller((int) $this->sellerProfile->id);
    }

    public function accountLabel(string $provider): string
    {
        $key = str_starts_with($provider, 'ekart:') ? substr($provider, strlen('ekart:')) : null;

        return $key !== null
            ? (string) config("shipping.ekart_accounts.{$key}.label", $provider)
            : \App\Shipping\Support\CarrierLabel::for($provider);
    }

    /**
     * Register the seller's pickup address with one courier account, or every account when $provider is null.
     */
    public function register(?string $provider = null): void
    {
        $this->authorize(AdminPermissions::SHIPPING_MANAGE);

        $this->contactPhone = (string) preg_replace('/[\s\-()]/', '', $this->contactPhone);
        $this->validate(['contactPhone' => ['required', 'regex:/^(\+?91)?[6-9]\d{9}$/']], [
            'contactPhone.regex' => 'Enter a 10-digit Indian mobile number.',
        ]);

        $address = $this->address;
        if (! $address) {
            session()->flash('pickup_error', 'This seller has no pickup address.');

            return;
        }

        $providers = app(CarrierManagerInterface::class)->providersFor();
        if ($provider !== null) {
            if (! in_array($provider, $providers, true)) {
                session()->flash('pickup_error', "Courier account [{$provider}] is not in use.");

                return;
            }
            $providers = [$provider];
        }

        $phone = substr((string) preg_replace('/\D/', '', $this->contactPhone), -10);
        $withPhone = new SellerPickupAddressDto(
            $address->sellerProfileId, $address->storeName, $phone, $address->email, $address->addressLine1,
            $address->addressLine2, $address->city, $address->state, $address->postalCode, $address->country,
            $address->gstin,
        );

        $registry = app(SellerWarehouseRegistry::class);
        $this->retryPausedLogins($providers);
        $done = [];
        $failed = [];
        foreach ($providers as $p) {
            try {
                $profile = $registry->register($withPhone, $p);
                $profile->is_registered
                    ? $done[] = $this->accountLabel($p).' ('.$profile->warehouse_alias.')'
                    : $failed[] = $this->accountLabel($p).': '.($profile->error_message ?: $profile->registration_status);
            } catch (\Throwable $e) {
                $failed[] = $this->accountLabel($p).': '.$e->getMessage();
            }
        }

        AdminActivityLogger::log('shipping.pickup_registered', $this->sellerProfile, ['providers' => $providers, 'registered' => $done, 'failed' => $failed]);

        if ($done !== []) {
            session()->flash('pickup_success', 'Registered with '.implode(', ', $done).'.');
        }
        if ($failed !== []) {
            session()->flash('pickup_error', 'Not registered: '.implode('; ', $failed));
        }

        unset($this->accounts, $this->history);
    }

    /**
     * A button pressed on purpose tries the login once more, even within the pause after a rejected login
     * (as Test Connection does); background calls stay paused.
     *
     * @param  list<string>  $providers
     */
    protected function retryPausedLogins(array $providers): void
    {
        $manager = app(CarrierManagerInterface::class);
        foreach ($providers as $provider) {
            $driver = $manager->driver($provider);
            if (method_exists($driver, 'forgetLoginFailure')) {
                $driver->forgetLoginFailure();
            }
        }
    }

    /**
     * Read the addresses one courier account has on file for this seller (live from the courier).
     */
    public function checkCourier(string $provider): void
    {
        $this->authorize(AdminPermissions::SHIPPING_VIEW);

        if (! in_array($provider, app(CarrierManagerInterface::class)->providersFor(), true)) {
            return;
        }

        $this->retryPausedLogins([$provider]);

        try {
            $this->courierAddresses[$provider] = app(SellerWarehouseRegistry::class)->courierAddresses((int) $this->sellerProfile->id, $provider);
        } catch (\Throwable $e) {
            unset($this->courierAddresses[$provider]);
            session()->flash('pickup_error', $this->accountLabel($provider).': '.$e->getMessage());
        }
    }
}; ?>

@php
    $badge = fn (?SellerShippingProfile $p) => match (true) {
        $p === null => ['Not registered', 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300'],
        $p->is_registered && $p->registration_status === 'registered' => ['Registered', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300'],
        $p->registration_status === 'pending_verification' => ['Waiting for OTP', 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300'],
        default => ['Failed', 'bg-red-100 text-red-800 dark:bg-red-900/50 dark:text-red-300'],
    };
    $currentHash = $this->address?->fingerprint();
@endphp

<div class="space-y-6">
    <div class="flex items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
        <a href="{{ route('admin.sellers.show', $sellerProfile) }}" wire:navigate class="hover:text-zinc-800 dark:hover:text-zinc-200">&larr; {{ $sellerProfile->store_name }}</a>
    </div>

    <div>
        <h1 class="text-xl font-extrabold text-zinc-900 dark:text-white">Pickup Address &amp; Courier Warehouses</h1>
        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
            Each courier account keeps its own copy of the seller's pickup address. Register it here before booking;
            booking also registers it the first time if needed.
        </p>
    </div>

    @if (session()->has('pickup_success'))
        <div data-test="pickup-success" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-xs font-semibold text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/50 dark:text-emerald-300">{{ session('pickup_success') }}</div>
    @endif
    @if (session()->has('pickup_error'))
        <div data-test="pickup-error" class="rounded-xl border border-red-200 bg-red-50 p-4 text-xs font-semibold text-red-800 dark:border-red-900/50 dark:bg-red-950/50 dark:text-red-300">{{ session('pickup_error') }}</div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <!-- The seller's pickup address -->
        <div class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-3">
            <h3 class="text-xs font-bold uppercase tracking-wider text-zinc-400 border-b border-zinc-100 pb-3 dark:border-zinc-800">Pickup address</h3>
            @if ($this->address)
                <div class="text-xs text-zinc-700 dark:text-zinc-300 space-y-0.5" data-test="pickup-address">
                    <p class="font-bold text-zinc-900 dark:text-white">{{ $this->address->storeName }}</p>
                    <p>{{ $this->address->addressLine1 }}</p>
                    @if ($this->address->addressLine2)<p>{{ $this->address->addressLine2 }}</p>@endif
                    <p>{{ $this->address->city }}, {{ $this->address->state }} - {{ $this->address->postalCode }}</p>
                    <p>{{ $this->address->country }}</p>
                    @if ($this->address->gstin)<p class="pt-1 text-zinc-500">GSTIN {{ $this->address->gstin }}</p>@endif
                </div>
                <p class="text-[11px] text-zinc-500">
                    The address belongs to the seller (Business details). To change it, allow the seller to edit
                    their details from the seller page; then register the new address here.
                </p>
            @else
                <p class="text-xs text-zinc-500">This seller has no pickup address.</p>
            @endif
        </div>

        <!-- Registration per courier account -->
        <div class="lg:col-span-2 rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-4">
            <h3 class="text-xs font-bold uppercase tracking-wider text-zinc-400 border-b border-zinc-100 pb-3 dark:border-zinc-800">Courier accounts</h3>

            @can('shipping.manage')
                <div class="flex flex-wrap items-end gap-3">
                    <div>
                        <label class="block text-xs font-bold text-zinc-700 dark:text-zinc-300 mb-1">Contact phone for the courier</label>
                        <input type="tel" wire:model="contactPhone" data-test="contact-phone" class="w-48 rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-900 dark:text-white" />
                        @error('contactPhone') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    @if (count($this->accounts) > 1)
                        <button type="button" wire:click="register" wire:loading.attr="disabled" data-test="register-all" class="rounded-xl bg-zinc-900 px-4 py-2 text-xs font-bold uppercase tracking-wider text-white hover:bg-zinc-800 dark:bg-zinc-100 dark:text-zinc-900">
                            Register on all accounts
                        </button>
                    @endif
                </div>
            @endcan

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="text-[10px] font-bold uppercase tracking-wider text-zinc-500">
                        <tr>
                            <th class="py-2 pr-4">Account</th>
                            <th class="py-2 pr-4">Status</th>
                            <th class="py-2 pr-4">Warehouse name</th>
                            <th class="py-2 pr-4">Last registered</th>
                            <th class="py-2 pr-4"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($this->accounts as $provider => $profile)
                            @php([$label, $classes] = $badge($profile))
                            <tr data-test="account-{{ $provider }}">
                                <td class="py-2 pr-4">
                                    <span class="font-bold text-zinc-900 dark:text-white">{{ $this->accountLabel($provider) }}</span>
                                    <span class="block font-mono text-[10px] text-zinc-400">{{ $provider }}</span>
                                </td>
                                <td class="py-2 pr-4">
                                    <span class="rounded px-1.5 py-0.5 text-[10px] font-bold uppercase {{ $classes }}">{{ $label }}</span>
                                    @if ($profile?->error_message && ! $profile->is_registered)
                                        <p class="mt-1 max-w-xs text-[11px] text-red-600 dark:text-red-400">{{ \Illuminate\Support\Str::limit($profile->error_message, 200) }}</p>
                                    @endif
                                </td>
                                <td class="py-2 pr-4 font-mono">{{ $profile?->warehouse_alias ?? '—' }}</td>
                                <td class="py-2 pr-4 text-zinc-500">{{ $profile?->last_registered_at ? \App\Support\DateFormatter::format($profile->last_registered_at) : '—' }}</td>
                                <td class="py-2 pr-4 whitespace-nowrap text-right space-x-2">
                                    @can('shipping.manage')
                                        <button type="button" wire:click="register('{{ $provider }}')" wire:loading.attr="disabled" data-test="register-{{ $provider }}" class="rounded-lg bg-indigo-600 px-3 py-1 text-[11px] font-bold text-white hover:bg-indigo-700">
                                            {{ $profile?->is_registered ? 'Register again' : 'Register' }}
                                        </button>
                                    @endcan
                                    <button type="button" wire:click="checkCourier('{{ $provider }}')" wire:loading.attr="disabled" data-test="check-{{ $provider }}" class="rounded-lg border border-zinc-300 px-3 py-1 text-[11px] font-bold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">
                                        Check on courier
                                    </button>
                                </td>
                            </tr>
                            @if (array_key_exists($provider, $courierAddresses))
                                <tr data-test="courier-addresses-{{ $provider }}">
                                    <td colspan="5" class="pb-3">
                                        <div class="rounded-xl bg-zinc-50 p-3 dark:bg-zinc-800/40">
                                            <p class="mb-2 text-[11px] font-bold text-zinc-600 dark:text-zinc-300">On file at {{ $this->accountLabel($provider) }}:</p>
                                            @forelse ($courierAddresses[$provider] as $courierAddress)
                                                <p class="text-[11px] text-zinc-700 dark:text-zinc-300">
                                                    <span class="font-mono font-bold">{{ $courierAddress['alias'] ?? '?' }}</span> &mdash;
                                                    {{ $courierAddress['address_line1'] ?? '' }}{{ ! empty($courierAddress['address_line2']) ? ', '.$courierAddress['address_line2'] : '' }},
                                                    {{ $courierAddress['city'] ?? '' }} {{ $courierAddress['state'] ?? '' }} {{ $courierAddress['pincode'] ?? '' }}
                                                    @if (! empty($courierAddress['phone'])) &bull; {{ $courierAddress['phone'] }} @endif
                                                </p>
                                            @empty
                                                <p class="text-[11px] text-zinc-500">No address for this seller on this account.</p>
                                            @endforelse
                                        </div>
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr><td colspan="5" class="py-3 text-zinc-500">No courier account needs a pickup address (carrier: {{ config('shipping.default') }}).</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Every warehouse recorded for the seller -->
    <div class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-3">
        <h3 class="text-xs font-bold uppercase tracking-wider text-zinc-400 border-b border-zinc-100 pb-3 dark:border-zinc-800">All registered warehouses</h3>
        <p class="text-[11px] text-zinc-500">Orders are collected from the address saved on the order, so warehouses for earlier addresses stay in use for older orders.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs" data-test="warehouse-history">
                <thead class="text-[10px] font-bold uppercase tracking-wider text-zinc-500">
                    <tr>
                        <th class="py-2 pr-4">Account</th>
                        <th class="py-2 pr-4">Warehouse name</th>
                        <th class="py-2 pr-4">PIN code</th>
                        <th class="py-2 pr-4">Status</th>
                        <th class="py-2 pr-4">Phone verified</th>
                        <th class="py-2 pr-4">Last registered</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($this->history as $row)
                        @php([$label, $classes] = $badge($row))
                        <tr>
                            <td class="py-2 pr-4">{{ $this->accountLabel($row->provider) }} <span class="font-mono text-[10px] text-zinc-400">{{ $row->provider }}</span></td>
                            <td class="py-2 pr-4 font-mono">
                                {{ $row->warehouse_alias }}
                                @if ($row->address_hash === $currentHash)
                                    <span class="ml-1 rounded bg-indigo-100 px-1 text-[10px] font-bold text-indigo-800 dark:bg-indigo-900/50 dark:text-indigo-300">current address</span>
                                @endif
                            </td>
                            <td class="py-2 pr-4">{{ $row->pincode }}</td>
                            <td class="py-2 pr-4"><span class="rounded px-1.5 py-0.5 text-[10px] font-bold uppercase {{ $classes }}">{{ $label }}</span></td>
                            <td class="py-2 pr-4">{{ $row->phone_verified ? 'Yes' : 'No' }}</td>
                            <td class="py-2 pr-4 text-zinc-500">{{ $row->last_registered_at ? \App\Support\DateFormatter::format($row->last_registered_at) : '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-3 text-zinc-500">No pickup address registered with a courier yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
