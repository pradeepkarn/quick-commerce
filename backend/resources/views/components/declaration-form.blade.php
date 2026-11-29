@props([
    'declaration' => [],
    'requiresBis' => false,
    'requiresFssai' => false,
])

{{-- A seller's declaration for a product (App\Catalog\Support\EditsDeclaration): what the law says customers must be shown --}}
@php
    $countries = \App\Catalog\Support\Countries::class;
    $country = (string) ($declaration['country_of_origin'] ?? '');
    $imported = $country !== '' && $countries::isImported($country);
    $hasPacker = (bool) ($declaration['has_packer'] ?? false);
    $input = 'mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-xs text-zinc-900 focus:border-zinc-500 focus:outline-hidden dark:border-zinc-700 dark:bg-zinc-800 dark:text-white';
    $label = 'block text-xs font-medium text-zinc-700 dark:text-zinc-300';
    $error = 'mt-1 text-xs text-red-600 dark:text-red-400';
    $link = 'text-[11px] font-semibold text-emerald-700 hover:underline dark:text-emerald-400';
@endphp

<section {{ $attributes->class('space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-800') }} data-test="declaration-form">
    <div>
        <h4 class="text-sm font-bold text-zinc-900 dark:text-white">Declarations</h4>
        <p class="text-xs text-zinc-500 dark:text-zinc-400">Copy these from the product's packaging. Customers see them on the product page.</p>
    </div>

    <div>
        <label for="declaration-country" class="{{ $label }}">Country of origin *</label>
        <select id="declaration-country" wire:model.live="declaration.country_of_origin" class="{{ $input }}">
            <option value="">Choose a country (type to jump)</option>
            @foreach ($countries::options() as $code => $name)
                <option value="{{ $code }}">{{ $name }}</option>
            @endforeach
        </select>
        @error('declaration.country_of_origin') <p class="{{ $error }}">{{ $message }}</p> @enderror
    </div>

    <div class="grid gap-3 sm:grid-cols-2">
        <div>
            <div class="flex items-center justify-between gap-2">
                <label for="declaration-manufacturer-name" class="{{ $label }}">Manufacturer name *</label>
                <button type="button" wire:click="useBusinessDetails('manufacturer')" class="{{ $link }}">Use my business details</button>
            </div>
            <input id="declaration-manufacturer-name" type="text" wire:model="declaration.manufacturer_name" maxlength="150" class="{{ $input }}" />
            @error('declaration.manufacturer_name') <p class="{{ $error }}">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="declaration-manufacturer-address" class="{{ $label }}">Manufacturer address *</label>
            <input id="declaration-manufacturer-address" type="text" wire:model="declaration.manufacturer_address" maxlength="500" class="{{ $input }}" />
            @error('declaration.manufacturer_address') <p class="{{ $error }}">{{ $message }}</p> @enderror
        </div>
    </div>

    <label class="flex items-center gap-2 text-xs font-medium text-zinc-700 dark:text-zinc-300">
        <input type="checkbox" wire:model.live="declaration.has_packer" class="rounded border-zinc-300 dark:border-zinc-700" data-test="declaration-has-packer" />
        Packed by someone else
    </label>

    @if ($hasPacker)
        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <div class="flex items-center justify-between gap-2">
                    <label for="declaration-packer-name" class="{{ $label }}">Packer name *</label>
                    <button type="button" wire:click="useBusinessDetails('packer')" class="{{ $link }}">Use my business details</button>
                </div>
                <input id="declaration-packer-name" type="text" wire:model="declaration.packer_name" maxlength="150" class="{{ $input }}" />
                @error('declaration.packer_name') <p class="{{ $error }}">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="declaration-packer-address" class="{{ $label }}">Packer address *</label>
                <input id="declaration-packer-address" type="text" wire:model="declaration.packer_address" maxlength="500" class="{{ $input }}" />
                @error('declaration.packer_address') <p class="{{ $error }}">{{ $message }}</p> @enderror
            </div>
        </div>
    @endif

    @if ($imported)
        <div class="grid gap-3 sm:grid-cols-2" data-test="declaration-importer">
            <div>
                <label for="declaration-importer-name" class="{{ $label }}">Importer name *</label>
                <input id="declaration-importer-name" type="text" wire:model="declaration.importer_name" maxlength="150" class="{{ $input }}" />
                @error('declaration.importer_name') <p class="{{ $error }}">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="declaration-importer-address" class="{{ $label }}">Importer address *</label>
                <input id="declaration-importer-address" type="text" wire:model="declaration.importer_address" maxlength="500" class="{{ $input }}" />
                @error('declaration.importer_address') <p class="{{ $error }}">{{ $message }}</p> @enderror
            </div>
        </div>
    @endif

    <div>
        <label for="declaration-consumer-care" class="{{ $label }}">Consumer care *</label>
        <input id="declaration-consumer-care" type="text" wire:model="declaration.consumer_care" maxlength="500" placeholder="Name, phone or email, and address, as printed on the pack" class="{{ $input }}" />
        @error('declaration.consumer_care') <p class="{{ $error }}">{{ $message }}</p> @enderror
        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Kept on record only. Customers see {{ brand_name() }} support as consumer care, never your phone or email.</p>
    </div>

    @if ($requiresFssai)
        <div data-test="declaration-fssai">
            <label for="declaration-fssai-licence" class="{{ $label }}">FSSAI licence number *</label>
            <input id="declaration-fssai-licence" type="text" inputmode="numeric" maxlength="14"
                   wire:model="declaration.fssai_licence" class="{{ $input }}" />
            @error('declaration.fssai_licence') <p class="{{ $error }}">{{ $message }}</p> @enderror
        </div>
    @endif

    @if ($requiresBis)
        <div data-test="declaration-bis">
            <label for="declaration-bis-licence" class="{{ $label }}">BIS licence number *</label>
            <input id="declaration-bis-licence" type="text" wire:model="declaration.bis_licence" maxlength="60" placeholder="e.g. CM/L-1234567" class="{{ $input }}" />
            <p class="mt-1 text-[11px] text-zinc-500 dark:text-zinc-400">Products in this category need the ISI mark. Give the licence number printed on the product.</p>
            @error('declaration.bis_licence') <p class="{{ $error }}">{{ $message }}</p> @enderror
        </div>
    @endif

    <label class="flex items-start gap-2 text-xs font-medium text-zinc-800 dark:text-zinc-200">
        <input type="checkbox" wire:model="declaration.confirmed" class="mt-0.5 rounded border-zinc-300 dark:border-zinc-700" data-test="declaration-confirmed" />
        These details match the product's packaging and are true.
    </label>
    @error('declaration.confirmed') <p class="{{ $error }}">{{ $message }}</p> @enderror
</section>
