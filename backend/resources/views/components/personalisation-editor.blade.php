@props([
    'fields' => [],
    'on' => false,
])

{{-- Seller's "Made to order" editor (App\Personalisation\EditsPersonalisationFields): the details customers give on the product page --}}
@php
    $rules = \App\Personalisation\PersonalisationRules::class;
    $hasPhoto = collect($fields)->contains('type', 'photo');
    $full = count($fields) >= $rules::MAX_FIELDS;
    $input = 'block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-xs text-zinc-900 focus:border-zinc-500 focus:outline-hidden dark:border-zinc-700 dark:bg-zinc-900 dark:text-white';
    $chip = 'rounded-full border border-zinc-300 bg-white px-3 py-1 text-[11px] font-semibold text-zinc-700 hover:bg-zinc-50 disabled:cursor-not-allowed disabled:opacity-40 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200';
@endphp

<section {{ $attributes->class('space-y-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-800') }} data-test="personalisation-editor">
    <label class="flex items-start gap-3">
        <input type="checkbox" wire:model.live="madeToOrder" class="mt-0.5 rounded border-zinc-300 dark:border-zinc-700" data-test="made-to-order-toggle" />
        <span>
            <span class="block text-sm font-bold text-zinc-900 dark:text-white">Made to order (personalised)</span>
            <span class="block text-xs text-zinc-500 dark:text-zinc-400">Customers give the names, message, date or photo that go on the product when they order. You see them on the order.</span>
        </span>
    </label>

    <div class="grid gap-3 text-[11px] sm:grid-cols-2" data-test="personalisation-rules">
        <div class="rounded-lg bg-emerald-50 p-3 text-emerald-900 dark:bg-emerald-950/30 dark:text-emerald-200">
            <p class="font-bold uppercase tracking-wide">You can ask for</p>
            <ul class="mt-1 list-disc space-y-0.5 pl-4">
                <li>Names, initials or a short message to print, engrave or cut</li>
                <li>A date, such as a birthday or anniversary</li>
                <li>One photo to print on the product</li>
                <li>Up to {{ $rules::MAX_FIELDS }} details, text up to {{ $rules::TEXT_MAX }} characters</li>
            </ul>
        </div>
        <div class="rounded-lg bg-red-50 p-3 text-red-900 dark:bg-red-950/30 dark:text-red-200">
            <p class="font-bold uppercase tracking-wide">Never ask for</p>
            <ul class="mt-1 list-disc space-y-0.5 pl-4">
                <li>Phone, WhatsApp, email, address or social media</li>
                <li>Aadhaar, PAN, passport or any ID</li>
                <li>Bank, UPI or card details</li>
                <li>Passwords, PINs or OTPs</li>
            </ul>
            <p class="mt-1">Khilauna gives you the delivery address with the order. Products that ask for these are not approved.</p>
        </div>
    </div>

    @if ($on)
        @error('personalisationFields') <p class="text-xs font-medium text-red-600 dark:text-red-400">{{ $message }}</p> @enderror

        <div class="space-y-3">
            @foreach ($fields as $i => $field)
                <div wire:key="personalisation-field-{{ $i }}" class="space-y-2 rounded-lg border border-zinc-200 bg-zinc-50 p-3 dark:border-zinc-800 dark:bg-zinc-900/50" data-test="personalisation-field-row">
                    <div class="grid gap-2 sm:grid-cols-[1fr_8rem_6rem_auto] sm:items-start">
                        <div>
                            <label class="text-[11px] font-semibold text-zinc-600 dark:text-zinc-400" for="pf-label-{{ $i }}">What to ask</label>
                            <input id="pf-label-{{ $i }}" type="text" wire:model.blur="personalisationFields.{{ $i }}.label" maxlength="{{ $rules::LABEL_MAX }}" placeholder="e.g. Child's name" class="{{ $input }} mt-1" />
                            @error("personalisationFields.$i.label") <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="text-[11px] font-semibold text-zinc-600 dark:text-zinc-400" for="pf-type-{{ $i }}">Type</label>
                            <select id="pf-type-{{ $i }}" wire:model.live="personalisationFields.{{ $i }}.type" class="{{ $input }} mt-1">
                                @foreach ($rules::TYPES as $type => $name)
                                    <option value="{{ $type }}">{{ $name }}</option>
                                @endforeach
                            </select>
                            @error("personalisationFields.$i.type") <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            @if (($field['type'] ?? 'text') === 'text')
                                <label class="text-[11px] font-semibold text-zinc-600 dark:text-zinc-400" for="pf-max-{{ $i }}">Max letters</label>
                                <input id="pf-max-{{ $i }}" type="number" min="1" max="{{ $rules::TEXT_MAX }}" wire:model.blur="personalisationFields.{{ $i }}.max" class="{{ $input }} mt-1" />
                                @error("personalisationFields.$i.max") <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                            @endif
                        </div>
                        <div class="flex items-center gap-3 sm:pt-6">
                            <label class="flex items-center gap-1.5 text-[11px] font-semibold text-zinc-700 dark:text-zinc-300">
                                <input type="checkbox" wire:model="personalisationFields.{{ $i }}.required" class="rounded border-zinc-300 dark:border-zinc-700" /> Required
                            </label>
                            <button type="button" wire:click="removePersonalisationField({{ $i }})" class="text-[11px] font-semibold text-red-600 hover:underline">Remove</button>
                        </div>
                    </div>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <div>
                            <input type="text" wire:model.blur="personalisationFields.{{ $i }}.help" maxlength="{{ $rules::HELP_MAX }}" placeholder="Hint for the customer (optional)" aria-label="Hint for the customer" class="{{ $input }}" />
                            @error("personalisationFields.$i.help") <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>
                        @if (($field['type'] ?? 'text') === 'text')
                            <div>
                                <input type="text" wire:model.blur="personalisationFields.{{ $i }}.placeholder" maxlength="{{ $rules::PLACEHOLDER_MAX }}" placeholder="Example answer (optional)" aria-label="Example answer" class="{{ $input }}" />
                                @error("personalisationFields.$i.placeholder") <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <span class="text-[11px] font-semibold text-zinc-500">Add:</span>
            <button type="button" wire:click="addPersonalisationField('names')" @disabled($full) class="{{ $chip }}">+ Names</button>
            <button type="button" wire:click="addPersonalisationField('message')" @disabled($full) class="{{ $chip }}">+ Message</button>
            <button type="button" wire:click="addPersonalisationField('date')" @disabled($full) class="{{ $chip }}">+ Date</button>
            <button type="button" wire:click="addPersonalisationField('photo')" @disabled($full || $hasPhoto) class="{{ $chip }}">+ Photo</button>
            <button type="button" wire:click="addPersonalisationField('text')" @disabled($full) class="{{ $chip }}">+ Other text</button>
            <span class="text-[11px] text-zinc-500">{{ count($fields) }}/{{ $rules::MAX_FIELDS }}</span>
        </div>

        @if ($fields !== [])
            <div class="rounded-lg border border-amber-200 bg-amber-50/60 p-3 dark:border-amber-900/50 dark:bg-amber-950/20" data-test="personalisation-preview">
                <p class="text-[10px] font-bold uppercase tracking-wide text-amber-800 dark:text-amber-300">Customers will be asked</p>
                <ul class="mt-1 space-y-0.5 text-xs text-zinc-800 dark:text-zinc-200">
                    @foreach ($fields as $field)
                        <li>
                            {{ filled($field['label'] ?? '') ? $field['label'] : '(no name yet)' }}
                            <span class="text-zinc-500">· {{ $rules::TYPES[$field['type'] ?? 'text'] ?? 'Text' }}{{ ($field['required'] ?? false) ? ', required' : ', optional' }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endif
</section>
