<?php

namespace App\Livewire\Maker;

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerService;
use App\Makers\MakerText;
use App\Makers\Models\Maker;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The artisan's own pickup address (docs/prompts/artisan-makers.md, A5b): where the courier collects their parcels
 * when their products ship from them (A5c). English letters, because it goes on courier labels.
 */
new #[Layout('layouts.maker')] class extends Component {
    /** @var array<string, string> pickup_* field => value */
    public array $address = [];

    public function mount(): void
    {
        $maker = $this->maker();
        foreach (Maker::PICKUP_FIELDS as $field) {
            $this->address[$field] = (string) ($maker->{$field} ?? '');
        }
        // A first-time helper: their name, district and state from the sign-up
        if (! $maker->hasPickupAddress()) {
            $this->address['pickup_name'] = $this->address['pickup_name'] ?: (string) ($maker->group_name ?: $maker->name);
            $this->address['pickup_district'] = $this->address['pickup_district'] ?: (string) $maker->district;
            $this->address['pickup_state'] = $this->address['pickup_state'] ?: (string) $maker->state;
            $this->address['pickup_phone'] = $this->address['pickup_phone'] ?: (string) $maker->mobile;
        }
    }

    public function maker(): Maker
    {
        $maker = EnsureMakerSignedIn::current();
        abort_if($maker === null, 403);

        return $maker;
    }

    public function save(MakerService $makers): void
    {
        $this->resetErrorBag();
        try {
            $makers->savePickupAddress($this->maker(), $this->address, MakerText::lang());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('address.'.$field, $messages[0]);
            }

            return;
        } catch (\DomainException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }
        session()->flash('maker_status', MakerText::t('pickup_saved'));
        $this->redirectRoute('maker.home');
    }
}; ?>

@php
    $t = fn (string $key, array $replace = []) => MakerText::t($key, $replace);
    $maker = $this->maker();
    $card = 'rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900';
    $input = 'mt-1 w-full rounded-xl border border-zinc-300 bg-white px-4 py-3 text-base dark:border-zinc-700 dark:bg-zinc-800';
    $label = 'block text-base font-semibold';
    $fields = [
        'pickup_name' => ['pickup_f_name', 'text', 120, 'name'],
        'pickup_address' => ['pickup_f_address', 'text', 250, 'street-address'],
        'pickup_landmark' => ['pickup_f_landmark', 'text', 120, null],
        'pickup_city' => ['pickup_f_city', 'text', 80, 'address-level2'],
        'pickup_district' => ['pickup_f_district', 'text', 100, null],
    ];
@endphp

<div class="space-y-5" data-test="maker-pickup">
    <div>
        <p class="mt-2 text-base text-zinc-600 dark:text-zinc-400">{{ $t('pickup_intro') }}</p>
    </div>

    @error('form') <p class="rounded-xl bg-red-50 p-3 text-base font-semibold text-red-800 dark:bg-red-950/40 dark:text-red-300">{{ $message }}</p> @enderror

    <form wire:submit="save" class="{{ $card }} space-y-4">
        <p class="rounded-xl bg-sky-50 p-3 text-base font-semibold text-sky-900 dark:bg-sky-950/40 dark:text-sky-200">{{ $t('pickup_english') }}</p>
        @foreach ($fields as $field => [$key, $type, $max, $auto])
            <div>
                <label for="pk-{{ $field }}" class="{{ $label }}">{{ $t($key) }}</label>
                <input id="pk-{{ $field }}" type="{{ $type }}" lang="en" maxlength="{{ $max }}" wire:model="address.{{ $field }}" @if ($auto) autocomplete="{{ $auto }}" @endif class="{{ $input }}" />
                @error('address.'.$field) <p class="mt-1 text-base text-red-600" data-test="pickup-error-{{ $field }}">{{ $message }}</p> @enderror
            </div>
        @endforeach
        <div class="grid grid-cols-2 gap-3">
            <div>
                <label for="pk-state" class="{{ $label }}">{{ $t('pickup_f_state') }}</label>
                <select id="pk-state" wire:model="address.pickup_state" class="{{ $input }}">
                    <option value="">{{ $t('f_pick_type') }}</option>
                    @foreach (\App\Support\CustomerAddressRules::STATES as $state)
                        <option value="{{ $state }}">{{ $state }}</option>
                    @endforeach
                </select>
                @error('address.pickup_state') <p class="mt-1 text-base text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="pk-pin" class="{{ $label }}">{{ $t('pickup_f_pincode') }}</label>
                <input id="pk-pin" type="text" inputmode="numeric" maxlength="6" autocomplete="postal-code" wire:model="address.pickup_pincode" class="{{ $input }}" />
                @error('address.pickup_pincode') <p class="mt-1 text-base text-red-600" data-test="pickup-error-pickup_pincode">{{ $message }}</p> @enderror
            </div>
        </div>
        <div>
            <label for="pk-phone" class="{{ $label }}">{{ $t('pickup_f_phone') }}</label>
            <input id="pk-phone" type="tel" inputmode="numeric" maxlength="16" autocomplete="tel" wire:model="address.pickup_phone" class="{{ $input }}" />
            @error('address.pickup_phone') <p class="mt-1 text-base text-red-600">{{ $message }}</p> @enderror
        </div>
        <button type="submit" class="w-full rounded-xl bg-emerald-600 px-4 py-3.5 text-lg font-bold text-white hover:bg-emerald-700" data-test="pickup-save">{{ $t('save_draft') }}</button>
        @if ($maker->pickup_updated_at)
            <p class="text-center text-sm text-zinc-500">{{ $t('pickup_changed', ['date' => $maker->pickup_updated_at->setTimezone(config('app.display_timezone', 'Asia/Kolkata'))->format('j M Y')]) }}</p>
        @endif
    </form>
</div>
