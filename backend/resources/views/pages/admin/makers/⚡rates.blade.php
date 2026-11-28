<?php

namespace App\Livewire\Admin;

use App\Enums\SellerStatus;
use App\Makers\Models\MakerSetting;
use App\Makers\PayoutCalculator;
use App\Models\SellerProfile;
use App\Models\Vertical;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Admin → Makers → Rates (docs/prompts/artisan-makers.md, A2): what Khilauna takes before it buys a maker's piece,
 * the house seller whose listings makers supply, and the product types that count as handicraft.
 */
new #[Layout('layouts.admin')] #[Title('Maker rates')] class extends Component {
    public string $houseSeller = '';

    public string $feePercent = '15';

    public string $gatewayPercent = '2';

    /** GST the gateway charges on its fee (A4b) */
    public string $gatewayGstPercent = '18';

    /** @var list<array{up_to_grams: string, rupees: string}> */
    public array $slabs = [];

    public string $extraPer500g = '40';

    public string $minPayout = '50';

    /** @var list<string> */
    public array $handicraftTypes = [];

    /** The public sign-up form: open or closed, and the message while closed */
    public string $signupState = 'open';

    public string $signupClosedMessage = '';

    /** Example for the live preview */
    public string $examplePrice = '999';

    public string $exampleGrams = '400';

    /** Example box (cm): shipping is charged on the box size when it weighs more */
    public string $exampleLength = '';

    public string $exampleWidth = '';

    public string $exampleHeight = '';

    public function exampleChargedKg(): ?float
    {
        return PayoutCalculator::chargedKg(
            (float) $this->exampleGrams > 0 ? (float) $this->exampleGrams / 1000 : null,
            ['length' => (float) $this->exampleLength, 'width' => (float) $this->exampleWidth, 'height' => (float) $this->exampleHeight],
        );
    }

    public function mount(): void
    {
        $this->authorize(AdminPermissions::MAKERS_VIEW);
        $s = MakerSetting::current();
        $this->houseSeller = (string) ($s->house_seller_profile_id ?? '');
        $this->feePercent = rtrim(rtrim((string) $s->fee_percent, '0'), '.');
        $this->gatewayPercent = rtrim(rtrim((string) $s->gateway_percent, '0'), '.');
        $this->gatewayGstPercent = rtrim(rtrim((string) $s->gateway_gst_percent, '0'), '.');
        $this->slabs = array_map(fn (array $slab) => ['up_to_grams' => (string) $slab['up_to_grams'], 'rupees' => (string) ($slab['paise'] / 100)], $s->slabs());
        $this->extraPer500g = (string) ($s->extra_per_500g_paise / 100);
        $this->minPayout = (string) ($s->min_payout_paise / 100);
        $this->handicraftTypes = array_map('strval', (array) $s->handicraft_vertical_ids);
        $this->signupState = $s->signup_open ? 'open' : 'closed';
        $this->signupClosedMessage = (string) $s->signup_closed_message;
    }

    /** Open or close /sell-handmade on its own, without saving the rates. */
    public function saveSignup(): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $this->validate(['signupState' => ['required', 'in:open,closed'], 'signupClosedMessage' => ['nullable', 'string', 'max:500']]);
        $open = $this->signupState === 'open';

        $setting = MakerSetting::query()->first() ?? new MakerSetting;
        $setting->fill(['signup_open' => $open, 'signup_closed_message' => trim($this->signupClosedMessage) ?: null])->save();

        AdminActivityLogger::log($open ? 'makers.signup_opened' : 'makers.signup_closed', null, []);
        session()->flash('rates_status', $open ? 'The sign-up page is open.' : 'The sign-up page is closed. It shows your message and takes no sign-ups.');
    }

    #[Computed]
    public function sellers()
    {
        return SellerProfile::query()->where('status', SellerStatus::Approved)->orderBy('store_name')->get(['id', 'store_name', 'gstin', 'pickup_state']);
    }

    #[Computed]
    public function verticals()
    {
        return Vertical::query()->orderBy('name')->get(['id', 'name', 'hsn_code', 'gst_rate']);
    }

    public function addSlab(): void
    {
        $this->slabs[] = ['up_to_grams' => '', 'rupees' => ''];
    }

    public function removeSlab(int $index): void
    {
        unset($this->slabs[$index]);
        $this->slabs = array_values($this->slabs);
    }

    /** @return array<string, mixed> */
    public function example(): array
    {
        $settings = new MakerSetting($this->asSettings());

        return (new PayoutCalculator($settings))->breakdown(
            (int) round((float) $this->examplePrice * 100),
            5.0,
            $this->exampleChargedKg(),
        );
    }

    public function save(): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $this->validate([
            'houseSeller' => ['required', 'exists:seller_profiles,id'],
            'feePercent' => ['required', 'numeric', 'min:0', 'max:60'],
            'gatewayPercent' => ['required', 'numeric', 'min:0', 'max:10'],
            'gatewayGstPercent' => ['required', 'numeric', 'min:0', 'max:28'],
            'slabs' => ['required', 'array', 'min:1', 'max:8'],
            'slabs.*.up_to_grams' => ['required', 'integer', 'min:1', 'max:50000', 'distinct'],
            'slabs.*.rupees' => ['required', 'numeric', 'min:0', 'max:5000'],
            'extraPer500g' => ['required', 'numeric', 'min:0', 'max:2000'],
            'minPayout' => ['required', 'numeric', 'min:0', 'max:100000'],
            'handicraftTypes.*' => ['integer', 'exists:verticals,id'],
        ], [
            'houseSeller.required' => 'Choose the default seller that sells makers\' products.',
            'slabs.*.up_to_grams.distinct' => 'Each slab needs its own weight.',
        ]);

        $setting = MakerSetting::query()->first() ?? new MakerSetting;
        $setting->fill($this->asSettings())->save();

        AdminActivityLogger::log('makers.rates_saved', null, ['fee_percent' => $this->feePercent, 'gateway_percent' => $this->gatewayPercent, 'gateway_gst_percent' => $this->gatewayGstPercent]);
        session()->flash('rates_status', 'Rates saved. New prices and orders use them; orders already placed keep the rates they were placed with.');
    }

    /** @return array<string, mixed> */
    protected function asSettings(): array
    {
        $slabs = array_values(array_filter(array_map(fn (array $slab) => is_numeric($slab['up_to_grams'] ?? null) && is_numeric($slab['rupees'] ?? null)
            ? ['up_to_grams' => (int) $slab['up_to_grams'], 'paise' => (int) round((float) $slab['rupees'] * 100)]
            : null, $this->slabs)));

        return [
            'house_seller_profile_id' => $this->houseSeller !== '' ? (int) $this->houseSeller : null,
            'fee_percent' => (string) (float) $this->feePercent,
            'gateway_percent' => (string) (float) $this->gatewayPercent,
            'gateway_gst_percent' => (string) (float) $this->gatewayGstPercent,
            'shipping_slabs' => $slabs,
            'extra_per_500g_paise' => (int) round((float) $this->extraPer500g * 100),
            'min_payout_paise' => (int) round((float) $this->minPayout * 100),
            'handicraft_vertical_ids' => array_values(array_map('intval', $this->handicraftTypes)),
        ];
    }
}; ?>

@php
    $canManage = (bool) auth('admin')->user()?->can(\App\Support\AdminPermissions::MAKERS_MANAGE);
    $input = 'mt-1 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 disabled:bg-zinc-50 disabled:text-zinc-700 dark:border-zinc-700 dark:disabled:bg-zinc-900 dark:disabled:text-zinc-200 dark:bg-zinc-800 dark:text-white';
    $label = 'text-xs font-bold text-zinc-700 dark:text-zinc-300';
    $card = 'rounded-2xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900';
    $rupees = fn (int $paise) => '₹'.number_format($paise / 100, 2);
    $ex = $this->example();
@endphp

<div class="space-y-6" data-test="maker-rates">
    <div>
        <a href="{{ route('admin.makers.index') }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">← Makers</a>
        <h1 class="mt-1 text-xl font-extrabold text-zinc-900 dark:text-white">Maker rates</h1>
        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">How Khilauna works out what it buys a maker's piece for. Always shown to makers as our purchase price, never as a commission.</p>
    </div>

    @if (session('rates_status'))
        <p class="rounded-lg bg-emerald-50 p-3 text-xs font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('rates_status') }}</p>
    @endif

    {{-- The public sign-up form on or off --}}
    <div class="{{ $card }} space-y-3" data-test="signup-switch">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Sign-up page <a href="{{ route('makers.sign-up') }}" target="_blank" class="font-normal text-sky-700 hover:underline dark:text-sky-400">/sell-handmade</a></h2>
            <span class="rounded-md px-2 py-0.5 text-xs font-semibold {{ \App\Makers\Models\MakerSetting::current()->signup_open ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300' : 'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300' }}" data-test="signup-state">{{ \App\Makers\Models\MakerSetting::current()->signup_open ? 'Open' : 'Closed' }}</span>
        </div>
        <div class="flex flex-wrap gap-4 text-sm text-zinc-700 dark:text-zinc-300">
            <label class="flex items-center gap-2"><input type="radio" wire:model.live="signupState" value="open" @disabled(! $canManage) /> Open: makers can sign up</label>
            <label class="flex items-center gap-2"><input type="radio" wire:model.live="signupState" value="closed" @disabled(! $canManage) /> Closed: no new sign-ups</label>
        </div>
        @if ($signupState === 'closed')
            <div>
                <label for="r-closed" class="{{ $label }}">Message shown while closed (empty = "Sign-ups are closed for now. Please come back later.", in Hindi or English)</label>
                <input id="r-closed" type="text" maxlength="500" wire:model="signupClosedMessage" @disabled(! $canManage) class="{{ $input }}" />
                @error('signupClosedMessage') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
        @endif
        @if ($canManage)
            <button type="button" wire:click="saveSignup" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-bold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900" data-test="save-signup">Save</button>
        @endif
    </div>

    <form wire:submit="save" class="grid gap-6 lg:grid-cols-2">
        <div class="space-y-6">
            <div class="{{ $card }} space-y-4">
                <div>
                    <label for="r-seller" class="{{ $label }}">Default seller (sells makers' products under its GST, unless a maker has their own)</label>
                    <select id="r-seller" wire:model="houseSeller" @disabled(! $canManage) class="{{ $input }}" data-test="house-seller">
                        <option value="">Choose</option>
                        @foreach ($this->sellers as $seller)
                            <option value="{{ $seller->id }}">{{ $seller->store_name }}{{ $seller->gstin ? ' · GST' : ' · no GST' }} · {{ $seller->pickup_state }}</option>
                        @endforeach
                    </select>
                    @error('houseSeller') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="r-fee" class="{{ $label }}">Khilauna fee (% of the price after GST)</label>
                        <input id="r-fee" type="number" step="0.01" wire:model.live.debounce.400ms="feePercent" @disabled(! $canManage) class="{{ $input }}" />
                        @error('feePercent') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="r-gateway" class="{{ $label }}">Payment gateway (% of the price)</label>
                        <input id="r-gateway" type="number" step="0.01" wire:model.live.debounce.400ms="gatewayPercent" @disabled(! $canManage) class="{{ $input }}" />
                        @error('gatewayPercent') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="r-gateway-gst" class="{{ $label }}">GST on the gateway charge (%)</label>
                        <input id="r-gateway-gst" type="number" step="0.01" wire:model.live.debounce.400ms="gatewayGstPercent" @disabled(! $canManage) class="{{ $input }}" data-test="gateway-gst" />
                        <p class="mt-1 text-[11px] text-zinc-500">The gateway adds 18% GST to its fee. Set 0 if your CA says it can be claimed back.</p>
                        @error('gatewayGstPercent') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="r-min" class="{{ $label }}">Lowest payout allowed (₹)</label>
                        <input id="r-min" type="number" step="1" wire:model="minPayout" @disabled(! $canManage) class="{{ $input }}" />
                    </div>
                </div>
            </div>

            <div class="{{ $card }} space-y-3">
                <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Fixed shipping by weight</h2>
                <p class="text-xs text-zinc-500">Deducted as a fixed amount so the maker knows the payout before pricing; Khilauna absorbs the real courier differences.</p>
                @foreach ($slabs as $i => $slab)
                    <div class="flex items-end gap-2" wire:key="slab-{{ $i }}">
                        <div class="flex-1"><label class="{{ $label }}">Up to (grams)</label><input type="number" wire:model.live.debounce.400ms="slabs.{{ $i }}.up_to_grams" @disabled(! $canManage) class="{{ $input }}" /></div>
                        <div class="flex-1"><label class="{{ $label }}">Amount (₹)</label><input type="number" step="1" wire:model.live.debounce.400ms="slabs.{{ $i }}.rupees" @disabled(! $canManage) class="{{ $input }}" /></div>
                        @if ($canManage && count($slabs) > 1)
                            <button type="button" wire:click="removeSlab({{ $i }})" class="mb-1 rounded-lg border border-zinc-300 px-2 py-1.5 text-xs dark:border-zinc-700">Remove</button>
                        @endif
                    </div>
                    @error('slabs.'.$i.'.up_to_grams') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                @endforeach
                @if ($canManage)
                    <button type="button" wire:click="addSlab" class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">+ Add a slab</button>
                @endif
                <div>
                    <label for="r-extra" class="{{ $label }}">Above the last slab: per extra 500 g (₹)</label>
                    <input id="r-extra" type="number" step="1" wire:model.live.debounce.400ms="extraPer500g" @disabled(! $canManage) class="{{ $input }}" />
                </div>
            </div>
        </div>

        <div class="space-y-6">
            <div class="{{ $card }}" data-test="rates-example">
                <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Example</h2>
                <div class="mt-3 grid grid-cols-2 gap-3">
                    <div><label class="{{ $label }}">Price to the customer (₹)</label><input type="number" wire:model.live.debounce.400ms="examplePrice" class="{{ $input }}" /></div>
                    <div><label class="{{ $label }}">Weight (grams)</label><input type="number" wire:model.live.debounce.400ms="exampleGrams" class="{{ $input }}" /></div>
                </div>
                <div class="mt-3 grid grid-cols-3 gap-3">
                    <div><label class="{{ $label }}">Box L (cm)</label><input type="number" min="0" wire:model.live.debounce.400ms="exampleLength" class="{{ $input }}" data-test="example-length" /></div>
                    <div><label class="{{ $label }}">W (cm)</label><input type="number" min="0" wire:model.live.debounce.400ms="exampleWidth" class="{{ $input }}" data-test="example-width" /></div>
                    <div><label class="{{ $label }}">H (cm)</label><input type="number" min="0" wire:model.live.debounce.400ms="exampleHeight" class="{{ $input }}" data-test="example-height" /></div>
                </div>
                @php $charged = $this->exampleChargedKg(); @endphp
                <p class="mt-2 text-xs text-zinc-500" data-test="example-charged">
                    Shipping charged on {{ $charged !== null ? rtrim(rtrim(number_format($charged, 2), '0'), '.').' kg' : '—' }}
                    (the weight or the box size L × W × H ÷ {{ config('shipping.volumetric_divisor', 5000) }}, whichever is more).
                </p>
                <table class="mt-4 w-full text-sm">
                    <tr><td class="py-1 text-zinc-600 dark:text-zinc-400">Price to the customer</td><td class="py-1 text-right">{{ $rupees($ex['price']) }}</td></tr>
                    <tr><td class="py-1 text-zinc-600 dark:text-zinc-400">GST 5% (included, Khilauna pays it)</td><td class="py-1 text-right">−{{ $rupees($ex['gst']) }}</td></tr>
                    <tr><td class="py-1 text-zinc-600 dark:text-zinc-400">Khilauna fee {{ $ex['fee_percent'] }}%</td><td class="py-1 text-right">−{{ $rupees($ex['fee']) }}</td></tr>
                    <tr><td class="py-1 text-zinc-600 dark:text-zinc-400">Payment gateway {{ $ex['gateway_percent'] }}%</td><td class="py-1 text-right">−{{ $rupees($ex['gateway']) }}</td></tr>
                    <tr><td class="py-1 text-zinc-600 dark:text-zinc-400">GST {{ $ex['gateway_gst_percent'] }}% on the gateway charge</td><td class="py-1 text-right">−{{ $rupees($ex['gateway_gst']) }}</td></tr>
                    <tr><td class="py-1 text-zinc-600 dark:text-zinc-400">Shipping (fixed{{ $charged !== null ? ', '.rtrim(rtrim(number_format($charged, 2), '0'), '.').' kg' : '' }})</td><td class="py-1 text-right">−{{ $rupees($ex['shipping']) }}</td></tr>
                    <tr class="border-t border-zinc-200 font-bold dark:border-zinc-700"><td class="py-2">Khilauna buys it for</td><td class="py-2 text-right" data-test="example-payout">{{ $rupees($ex['payout']) }}</td></tr>
                </table>
            </div>

            <div class="{{ $card }} space-y-2">
                <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Handicraft product types</h2>
                <p class="text-xs text-zinc-500">A handmade maker without GST may only supply these (the GST handicraft exemption; dolls and toys of textile, felt or crochet). Check with your CA.</p>
                <div class="max-h-64 space-y-1 overflow-y-auto">
                    @foreach ($this->verticals as $vertical)
                        <label class="flex items-center gap-2 text-sm text-zinc-700 dark:text-zinc-300">
                            <input type="checkbox" wire:model="handicraftTypes" value="{{ $vertical->id }}" @disabled(! $canManage) class="rounded" />
                            {{ $vertical->name }} <span class="text-xs text-zinc-400">HSN {{ $vertical->hsn_code }} · {{ rtrim(rtrim(number_format($vertical->gst_rate, 2), '0'), '.') }}%</span>
                        </label>
                    @endforeach
                </div>
            </div>

            @if ($canManage)
                <button type="submit" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-bold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900" data-test="save-rates">Save rates</button>
            @endif
        </div>
    </form>
</div>
