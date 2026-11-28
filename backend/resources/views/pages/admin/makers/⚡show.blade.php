<?php

namespace App\Livewire\Admin;

use App\Makers\MakerPinService;
use App\Makers\MakerProductService;
use App\Makers\MakerPurchaseService;
use App\Makers\MakerService;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerConsent;
use App\Makers\Models\MakerListing;
use App\Makers\Models\MakerSetting;
use App\Models\Listing;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * One maker (docs/prompts/artisan-makers.md, A1): details, how we buy from them, payment details for the first
 * payment, consent history, and withdrawing consent.
 */
new #[Layout('layouts.admin')] class extends Component {
    use WithFileUploads;

    #[Locked]
    public int $makerId;

    /** A2: finding a house-seller listing to link */
    public string $listingSearch = '';

    public bool $madeByHand = false;

    /** @var array<int, string> maker listing id => price in rupees being typed */
    public array $prices = [];

    public string $story = '';

    /** A3: recording a payment, and ordering pieces for stock */
    public string $paymentAmount = '';

    public string $paymentUtr = '';

    public string $paymentDate = '';

    /** @var array<int, string> maker listing id => pieces to order for stock */
    public array $stockQty = [];

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $storyPhoto = null;

    /** @var array<string, string> */
    public array $details = [];

    /** @var array<string, mixed> */
    public array $settings = [];

    public string $withdrawChannel = 'phone_call';

    /** A5a: the seller account that sells this maker's products ('' = the default seller in Rates) */
    public string $sellerId = '';

    /** A5c: their products ship from their own pickup address on the seller's behalf */
    public bool $shipsFromOwnAddress = false;

    /** @var array<string, string> A5b: the maker's pickup address (they set it on their page; admin can correct it) */
    public array $pickup = [];

    public bool $confirmWithdraw = false;

    public function mount(Maker $maker): void
    {
        $this->authorize(AdminPermissions::MAKERS_VIEW);
        $this->makerId = $maker->id;
        $this->fillFrom($maker);
    }

    public function maker(): Maker
    {
        return Maker::with('consents')->findOrFail($this->makerId);
    }

    public function save(MakerService $makers): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $maker = $this->maker();

        try {
            $makers->update($maker, $this->details, $this->settings);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError(array_key_exists($field, $this->details) ? 'details.'.$field : 'settings.'.$field, $messages[0]);
            }

            return;
        } catch (\DomainException $e) {
            $this->addError('details.mobile', $e->getMessage());

            return;
        }

        // Never log payment details themselves
        AdminActivityLogger::log('makers.updated', $maker, ['tax_model' => $this->settings['tax_model'] ?? null]);
        $this->fillFrom($maker->fresh() ?? $maker);
        session()->flash('maker_status', 'Saved.');
    }

    public function activate(MakerService $makers): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        try {
            $makers->activate($this->maker());
            AdminActivityLogger::log('makers.activated', $this->maker(), []);
            session()->flash('maker_status', 'Marked active.');
        } catch (\DomainException $e) {
            session()->flash('maker_error', $e->getMessage());
        }
    }

    /** A4a: a new sign-in PIN for the maker's own page, shown once to send on WhatsApp (never logged or stored as typed). */
    public function issuePin(MakerPinService $pins): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $maker = $this->maker();
        try {
            $pin = $pins->issue($maker, (int) auth('admin')->id());
        } catch (\DomainException $e) {
            session()->flash('maker_error', $e->getMessage());

            return;
        }
        AdminActivityLogger::log('makers.pin_set', $maker, []);
        session()->flash('maker_new_pin', $pin);
    }

    public function withdraw(MakerService $makers): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $this->validate(['confirmWithdraw' => ['accepted']], ['confirmWithdraw.accepted' => 'Tick the box to confirm.']);

        $maker = $this->maker();
        $makers->withdraw($maker, $this->withdrawChannel, (int) auth('admin')->id());
        AdminActivityLogger::log('makers.consent_withdrawn', $maker, ['channel' => $this->withdrawChannel]);
        $this->fillFrom($maker->fresh() ?? $maker);
        $this->confirmWithdraw = false;
        session()->flash('maker_status', 'Consent withdrawn. Their personal details and photos are deleted.');
    }

    /**
     * A5a: who sells this maker's products. Only approved sellers with a GSTIN (the bill is theirs). Products already
     * made stay with the seller they were made for.
     */
    /** A5b: admin corrects the maker's pickup address (same checks as on their page; logged). */
    public function savePickup(MakerService $makers): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $this->resetErrorBag();
        try {
            $makers->savePickupAddress($this->maker(), $this->pickup, 'en', (int) auth('admin')->id());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('pickup.'.$field, $messages[0]);
            }

            return;
        } catch (\DomainException $e) {
            session()->flash('maker_error', $e->getMessage());

            return;
        }
        session()->flash('maker_status', 'Pickup address saved.');
    }

    /**
     * A5c: switch on shipping from the maker's own address (needs their pickup address). Only new orders: packages
     * already placed keep the address they were placed with.
     */
    public function saveShipping(): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $this->resetErrorBag('shipsFromOwnAddress');
        $maker = $this->maker();
        if ($this->shipsFromOwnAddress && ! $maker->hasPickupAddress()) {
            $this->addError('shipsFromOwnAddress', 'Their pickup address is needed first (they add it on their page, or fill it in below).');
            $this->shipsFromOwnAddress = false;

            return;
        }
        $maker->forceFill(['ships_from_own_address' => $this->shipsFromOwnAddress])->save();
        AdminActivityLogger::log('makers.ships_from_own_address', $maker, ['on' => $this->shipsFromOwnAddress]);
        session()->flash('maker_status', $this->shipsFromOwnAddress
            ? 'New orders of their products ship from their own address: they pack and hand them to the courier.'
            : 'Their products ship from the seller again (they send pieces to the seller).');
    }

    public function saveSeller(): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $this->resetErrorBag('sellerId');
        $maker = $this->maker();
        $id = $this->sellerId === '' ? null : (int) $this->sellerId;
        if ($id !== null && ! \App\Models\SellerProfile::whereKey($id)->where('status', \App\Enums\SellerStatus::Approved)->whereNotNull('gstin')->exists()) {
            $this->addError('sellerId', 'Choose an approved seller with a GSTIN.');

            return;
        }
        $maker->forceFill(['seller_profile_id' => $id])->save();
        AdminActivityLogger::log('makers.seller_set', $maker, ['seller_profile_id' => $id]);
        session()->flash('maker_status', $id === null ? 'They sell through the default seller.' : 'Seller saved. New products of this maker go to that seller.');
    }

    /** Listings of the maker's seller matching the search that no maker supplies yet. */
    public function listingMatches()
    {
        $seller = $this->maker()->sellerProfileId();
        $term = trim($this->listingSearch);
        if ($seller === null || mb_strlen($term) < 2) {
            return collect();
        }

        return Listing::query()->with('variant.product')
            ->where('seller_profile_id', $seller)
            ->whereNotIn('id', MakerListing::query()->select('listing_id'))
            ->where(fn ($q) => $q->where('sku', 'like', "%{$term}%")
                ->orWhereHas('variant.product', fn ($p) => $p->where('title', 'like', "%{$term}%")))
            ->limit(10)->get();
    }

    public function linkListing(int $listingId, MakerProductService $products): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        try {
            $link = $products->link($this->maker(), Listing::findOrFail($listingId), (int) auth('admin')->id(), $this->madeByHand);
            AdminActivityLogger::log('makers.listing_linked', $this->maker(), ['listing_id' => $listingId, 'made_by_hand' => $this->madeByHand]);
            $this->listingSearch = '';
            $this->madeByHand = false;
            $this->prices[$link->id] = (string) ($link->listing->selling_price / 100);
            session()->flash('maker_status', 'Product linked. Check it, then approve it to show "Handmade by …".');
        } catch (\DomainException $e) {
            session()->flash('maker_error', $e->getMessage());
        }
    }

    public function savePrice(int $linkId, MakerProductService $products): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $link = MakerListing::with('listing')->where('maker_id', $this->makerId)->findOrFail($linkId);
        $this->resetErrorBag('prices.'.$linkId);
        try {
            $products->setPrice($link, (int) round((float) ($this->prices[$linkId] ?? 0) * 100));
            AdminActivityLogger::log('makers.price_set', $this->maker(), ['listing_id' => $link->listing_id, 'price_paise' => $link->listing->selling_price]);
            session()->flash('maker_status', 'Price saved on the product.');
        } catch (\DomainException $e) {
            $this->addError('prices.'.$linkId, $e->getMessage());
        }
    }

    public function approveListing(int $linkId, MakerProductService $products): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $products->approve(MakerListing::with('maker')->where('maker_id', $this->makerId)->findOrFail($linkId), (int) auth('admin')->id());
        session()->flash('maker_status', 'Approved: the product now shows "Handmade by …".');
    }

    public function unapproveListing(int $linkId, MakerProductService $products): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $products->unapprove(MakerListing::where('maker_id', $this->makerId)->findOrFail($linkId));
    }

    public function unlinkListing(int $linkId, MakerProductService $products): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $link = MakerListing::where('maker_id', $this->makerId)->findOrFail($linkId);
        $products->unlink($link);
        AdminActivityLogger::log('makers.listing_unlinked', $this->maker(), ['listing_id' => $link->listing_id]);
        unset($this->prices[$linkId]);
    }

    public function recordPayment(MakerPurchaseService $purchases): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $this->resetErrorBag('payment');
        try {
            $date = $this->paymentDate !== '' ? \Carbon\CarbonImmutable::parse($this->paymentDate) : now();
            if ($date->isFuture()) {
                throw new \DomainException('The payment date can\'t be in the future.');
            }
            $entry = $purchases->recordPayment($this->maker(), (int) round((float) $this->paymentAmount * 100), $this->paymentUtr, $date, (int) auth('admin')->id());
            AdminActivityLogger::log('makers.payment_recorded', $this->maker(), ['amount_paise' => -$entry->amount_paise, 'utr' => $entry->utr]);
            $this->reset(['paymentAmount', 'paymentUtr', 'paymentDate']);
            session()->flash('maker_status', 'Payment recorded.');
        } catch (\DomainException $e) {
            $this->addError('payment', $e->getMessage());
        } catch (\Carbon\Exceptions\InvalidFormatException) {
            $this->addError('payment', 'Enter the date the money was sent.');
        }
    }

    public function orderForStock(int $linkId, MakerPurchaseService $purchases): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $link = MakerListing::with('maker', 'listing.variant.product')->where('maker_id', $this->makerId)->findOrFail($linkId);
        try {
            $po = $purchases->raiseForStock($link, (int) ($this->stockQty[$linkId] ?? 0), (int) auth('admin')->id());
            AdminActivityLogger::log('makers.purchase_order_raised', $this->maker(), ['purchase_order' => $po->number]);
            unset($this->stockQty[$linkId]);
            $this->redirectRoute('admin.makers.purchase-orders.show', $po, navigate: true);
        } catch (\DomainException $e) {
            $this->addError('stockQty.'.$linkId, $e->getMessage());
        }
    }

    public function saveStory(): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $this->validate(['story' => ['nullable', 'string', 'max:3000'], 'storyPhoto' => ['nullable', 'image', 'max:4096']]);
        $maker = $this->maker();
        if ($maker->status === Maker::WITHDRAWN) {
            return;
        }
        $photo = $maker->story_photo;
        if ($this->storyPhoto) {
            if (filled($photo)) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete((string) $photo);
            }
            $photo = $this->storyPhoto->store("makers/{$maker->id}", 'public') ?: null;
        }
        $maker->update(['story' => trim($this->story) ?: null, 'story_photo' => $photo]);
        $maker->ensureSlug();
        $this->storyPhoto = null;
        session()->flash('maker_status', 'Story saved.');
    }

    protected function fillFrom(Maker $maker): void
    {
        $this->sellerId = (string) ($maker->seller_profile_id ?? '');
        $this->shipsFromOwnAddress = (bool) $maker->ships_from_own_address;
        foreach (Maker::PICKUP_FIELDS as $field) {
            $this->pickup[$field] = (string) ($maker->{$field} ?? '');
        }
        $this->story = (string) $maker->story;
        foreach ($maker->makerListings()->with('listing')->get() as $link) {
            $this->prices[$link->id] ??= (string) ($link->listing->selling_price / 100);
        }
        $this->details = [
            'name' => $maker->name, 'group_name' => (string) $maker->group_name, 'mobile' => $maker->mobile,
            'alt_mobile' => (string) $maker->alt_mobile, 'email' => (string) $maker->email, 'craft' => $maker->craft,
            'district' => (string) $maker->district, 'state' => $maker->state,
        ];
        $canManage = (bool) auth('admin')->user()?->can(AdminPermissions::MAKERS_MANAGE);
        $this->settings = [
            'tax_model' => (string) $maker->tax_model,
            'is_artisan' => $maker->is_artisan,
            'notes' => (string) $maker->notes,
            // Payment details reach the browser only for admins who may change them
            'pan' => $canManage ? (string) $maker->pan : '',
            'udyam_number' => $canManage ? (string) $maker->udyam_number : '',
            'bank_account_holder' => $canManage ? (string) $maker->bank_account_holder : '',
            'bank_account_number' => $canManage ? (string) $maker->bank_account_number : '',
            'bank_ifsc' => $canManage ? (string) $maker->bank_ifsc : '',
            'address' => $canManage ? (string) $maker->address : '',
            'pincode' => (string) $maker->pincode,
        ];
    }
}; ?>

@php
    $maker = $this->maker();
    $canManage = (bool) auth('admin')->user()?->can(\App\Support\AdminPermissions::MAKERS_MANAGE);
    $editable = $canManage && $maker->status !== \App\Makers\Models\Maker::WITHDRAWN;
    $input = 'mt-1 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 disabled:bg-zinc-50 disabled:text-zinc-700 dark:border-zinc-700 dark:disabled:bg-zinc-900 dark:disabled:text-zinc-200 dark:bg-zinc-800 dark:text-white';
    $label = 'text-xs font-bold text-zinc-700 dark:text-zinc-300';
    $card = 'rounded-2xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900';
@endphp

<div class="space-y-6" data-test="maker-show">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <a href="{{ route('admin.makers.index') }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">← Makers</a>
            <h1 class="mt-1 text-xl font-extrabold text-zinc-900 dark:text-white">{{ $maker->name }}</h1>
            <p class="text-xs text-zinc-500">{{ \App\Makers\Models\Maker::STATUSES[$maker->status] ?? $maker->status }} · added @date($maker->created_at) {{ $maker->source === 'web_form' ? 'from the sign-up page' : 'by admin' }}</p>
        </div>
        @if ($canManage && $maker->status === \App\Makers\Models\Maker::LEAD)
            <button type="button" wire:click="activate" class="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-700" data-test="activate-maker">Mark active</button>
        @endif
    </div>

    @if (session('maker_status'))
        <p class="rounded-lg bg-emerald-50 p-3 text-xs font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('maker_status') }}</p>
    @endif
    @if (session('maker_error'))
        <p class="rounded-lg bg-red-50 p-3 text-xs font-semibold text-red-800 dark:bg-red-950/40 dark:text-red-300">{{ session('maker_error') }}</p>
    @endif

    @if ($maker->status === \App\Makers\Models\Maker::ACTIVE || filled($maker->pin_hash))
        @php
            $newPin = session('maker_new_pin');
            $signInUrl = route('maker.login');
            $locked = $maker->pin_locked_until !== null && $maker->pin_locked_until->isFuture();
        @endphp
        <x-admin.support-sign-in :account="$maker" type="maker" />
        <div class="{{ $card }}" data-test="maker-sign-in">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Their own page (sign-in)</h2>
                    <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-400">
                        @if (blank($maker->pin_hash))
                            No PIN yet: they can't sign in.
                        @elseif ($maker->pin_must_change)
                            PIN set by admin @datetime($maker->pin_set_at); they choose their own when they first sign in.
                        @else
                            They use their own PIN (since @datetime($maker->pin_set_at)).
                        @endif
                        @if ($maker->last_signed_in_at)
                            Last signed in @datetime($maker->last_signed_in_at).
                        @endif
                    </p>
                    @if ($locked)
                        <p class="mt-1 text-xs font-semibold text-red-700 dark:text-red-400">Locked after wrong PINs until @datetime($maker->pin_locked_until); a new PIN unlocks it.</p>
                    @endif
                    <p class="mt-1 text-xs text-zinc-500">Sign-in page: <span class="font-mono">{{ $signInUrl }}</span></p>
                </div>
                @if ($canManage && $maker->status === \App\Makers\Models\Maker::ACTIVE)
                    <button type="button" wire:click="issuePin" wire:confirm="{{ filled($maker->pin_hash) ? 'Make a new PIN? Their old PIN stops working and their phone is signed out.' : 'Make a PIN for this maker?' }}"
                            class="rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-bold text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900" data-test="issue-pin">{{ filled($maker->pin_hash) ? 'New PIN' : 'Set PIN' }}</button>
                @endif
            </div>
            @if ($newPin)
                @php
                    $message = implode(PHP_EOL, [
                        'Khilauna maker page: '.$signInUrl,
                        'Mobile: '.$maker->mobile,
                        'PIN: '.$newPin,
                        'Please choose your own PIN after signing in. / साइन इन के बाद अपना PIN चुनें।',
                    ]);
                @endphp
                <div class="mt-4 rounded-xl border border-amber-300 bg-amber-50 p-4 dark:border-amber-800 dark:bg-amber-950/30" data-test="new-pin">
                    <p class="text-xs font-semibold text-amber-900 dark:text-amber-200">New PIN, shown only now. Send it to {{ $maker->mobile }} on WhatsApp:</p>
                    <p class="mt-2 font-mono text-3xl font-extrabold tracking-[0.3em] text-zinc-900 dark:text-white">{{ $newPin }}</p>
                    <textarea readonly rows="4" class="mt-3 w-full rounded-lg border border-amber-200 bg-white p-2 text-xs dark:border-amber-900 dark:bg-zinc-900 dark:text-zinc-100" onclick="this.select()">{{ $message }}</textarea>
                    <p class="mt-1 text-[11px] text-zinc-500">Copy and paste it into WhatsApp. (Not sent as a link, so the PIN stays out of browser history.)</p>
                </div>
            @endif
        </div>
    @endif

    <form wire:submit="save" class="grid gap-6 lg:grid-cols-2">
        <div class="{{ $card }} space-y-4">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Details</h2>
            @foreach (['name' => 'Name', 'group_name' => 'Group or SHG name', 'mobile' => 'Mobile', 'alt_mobile' => 'Other mobile', 'email' => 'Email', 'craft' => 'What they make', 'district' => 'District'] as $field => $fieldLabel)
                <div>
                    <label for="mk-{{ $field }}" class="{{ $label }}">{{ $fieldLabel }}</label>
                    <input id="mk-{{ $field }}" type="text" wire:model="details.{{ $field }}" @disabled(! $editable) class="{{ $input }}" />
                    @error('details.'.$field) <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            @endforeach
            <div>
                <label for="mk-state" class="{{ $label }}">State</label>
                <select id="mk-state" wire:model="details.state" @disabled(! $editable) class="{{ $input }}">
                    @foreach (\App\Support\CustomerAddressRules::STATES as $stateName)
                        <option value="{{ $stateName }}">{{ $stateName }}</option>
                    @endforeach
                </select>
            </div>
            @if ((array) $maker->photos !== [])
                <div>
                    <p class="{{ $label }}">Photos they sent</p>
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach ((array) $maker->photos as $i => $photo)
                            <a href="{{ route('admin.makers.file', [$maker, 'photo', $i]) }}" target="_blank"><img src="{{ route('admin.makers.file', [$maker, 'photo', $i]) }}" alt="Photo {{ $i + 1 }}" class="size-24 rounded-lg object-cover" loading="lazy"></a>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        <div class="space-y-6">
            <div class="{{ $card }} space-y-4">
                <h2 class="text-sm font-bold text-zinc-900 dark:text-white">How we buy from them</h2>
                <div>
                    <label for="mk-tax" class="{{ $label }}">Tax model</label>
                    <select id="mk-tax" wire:model="settings.tax_model" @disabled(! $editable) class="{{ $input }}" data-test="maker-tax-model">
                        <option value="">Not set yet</option>
                        @foreach (\App\Makers\Models\Maker::TAX_MODELS as $value => $taxLabel)
                            <option value="{{ $value }}">{{ $taxLabel }}</option>
                        @endforeach
                    </select>
                    @error('settings.tax_model') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                @php
                    $sellerChoices = \App\Models\SellerProfile::where('status', \App\Enums\SellerStatus::Approved)->whereNotNull('gstin')->orderBy('store_name')->get(['id', 'store_name', 'pickup_state']);
                    $defaultSeller = \App\Models\SellerProfile::find(\App\Makers\Models\MakerSetting::current()->house_seller_profile_id);
                @endphp
                <div data-test="maker-seller">
                    <label for="mk-seller" class="{{ $label }}">Sells through (their products are listed, invoiced and paid by this seller)</label>
                    <div class="mt-1 flex gap-2">
                        <select id="mk-seller" wire:model="sellerId" @disabled(! $editable) class="{{ $input }} mt-0">
                            <option value="">Default seller{{ $defaultSeller ? ': '.$defaultSeller->store_name : ' (not set in Rates)' }}</option>
                            @foreach ($sellerChoices as $choice)
                                <option value="{{ $choice->id }}">{{ $choice->store_name }}{{ $choice->pickup_state ? ' · '.$choice->pickup_state : '' }}</option>
                            @endforeach
                        </select>
                        @if ($editable)
                            <button type="button" wire:click="saveSeller" class="shrink-0 rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-bold text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900" data-test="save-maker-seller">Save</button>
                        @endif
                    </div>
                    @error('sellerId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div data-test="maker-ships-direct">
                    <label class="flex items-start gap-2 text-sm text-zinc-700 dark:text-zinc-300">
                        <input type="checkbox" wire:model="shipsFromOwnAddress" @disabled(! $editable) class="mt-0.5 rounded" />
                        <span>
                            <span class="font-semibold">Ships from their own address</span>
                            <span class="block text-xs text-zinc-500">Their products get their own package, collected by the courier from their pickup address; they print the label and invoice on their page and hand it over. The seller still books the courier and issues the invoice from its own address. Off: they send pieces to the seller.</span>
                        </span>
                    </label>
                    @if ($editable)
                        <button type="button" wire:click="saveShipping" class="mt-2 rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-bold text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900" data-test="save-ships-direct">Save</button>
                    @endif
                    @error('shipsFromOwnAddress') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <label class="flex items-center gap-2 text-sm text-zinc-700 dark:text-zinc-300">
                    <input type="checkbox" wire:model="settings.is_artisan" @disabled(! $editable) class="rounded" /> Show as an artisan ("Handmade by …" badge)
                </label>
                <div>
                    <label for="mk-notes" class="{{ $label }}">Notes</label>
                    <textarea id="mk-notes" wire:model="settings.notes" rows="3" @disabled(! $editable) class="{{ $input }}"></textarea>
                </div>
            </div>

            <div class="{{ $card }} space-y-3" data-test="maker-pickup-admin">
                <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Pickup address <span class="font-normal text-zinc-500">(the maker sets it on their page; used when their products ship from them)</span></h2>
                <p class="text-xs text-zinc-500">
                    @if ($maker->hasPickupAddress())
                        Set{{ $maker->pickup_updated_at ? ' · last changed '.$maker->pickup_updated_at->setTimezone(config('app.display_timezone', 'Asia/Kolkata'))->format('j M Y, g:i A') : '' }}
                    @else
                        Not set yet.
                    @endif
                </p>
                @if ($canManage)
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach (['pickup_name' => 'Name on the parcel', 'pickup_phone' => 'Courier phone', 'pickup_address' => 'House, street, village or locality', 'pickup_landmark' => 'Landmark', 'pickup_city' => 'Town or city', 'pickup_district' => 'District', 'pickup_pincode' => 'PIN code'] as $field => $fieldLabel)
                            <div class="{{ $field === 'pickup_address' ? 'sm:col-span-2' : '' }}">
                                <label for="pk-{{ $field }}" class="{{ $label }}">{{ $fieldLabel }}</label>
                                <input id="pk-{{ $field }}" type="text" wire:model="pickup.{{ $field }}" @disabled(! $editable) class="{{ $input }}" />
                                @error('pickup.'.$field) <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        @endforeach
                        <div>
                            <label for="pk-state" class="{{ $label }}">State</label>
                            <select id="pk-state" wire:model="pickup.pickup_state" @disabled(! $editable) class="{{ $input }}">
                                <option value="">Choose</option>
                                @foreach (\App\Support\CustomerAddressRules::STATES as $stateName)
                                    <option value="{{ $stateName }}">{{ $stateName }}</option>
                                @endforeach
                            </select>
                            @error('pickup.pickup_state') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    @if ($editable)
                        <button type="button" wire:click="savePickup" class="rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-bold text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900" data-test="save-pickup">Save pickup address</button>
                    @endif
                @elseif ($maker->hasPickupAddress())
                    <p class="text-sm">{{ $maker->pickup_name }}, {{ $maker->pickup_city }}, {{ $maker->pickup_state }} {{ $maker->pickup_pincode }}</p>
                @endif
            </div>

            <div class="{{ $card }} space-y-4" data-test="maker-payment-details">
                <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Payment details <span class="font-normal text-zinc-500">(needed before the first payment; stored encrypted)</span></h2>
                @if ($canManage)
                    <div class="grid gap-4 sm:grid-cols-2">
                        @foreach (['pan' => 'PAN', 'udyam_number' => 'Udyam number (if any)', 'bank_account_holder' => 'Account holder', 'bank_account_number' => 'Account number', 'bank_ifsc' => 'IFSC', 'pincode' => 'PIN code'] as $field => $fieldLabel)
                            <div>
                                <label for="mk-{{ $field }}" class="{{ $label }}">{{ $fieldLabel }}</label>
                                <input id="mk-{{ $field }}" type="text" wire:model="settings.{{ $field }}" @disabled(! $editable) class="{{ $input }} font-mono" />
                                @error('settings.'.$field) <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        @endforeach
                    </div>
                    <div>
                        <label for="mk-address" class="{{ $label }}">Address (for the purchase voucher)</label>
                        <textarea id="mk-address" wire:model="settings.address" rows="2" @disabled(! $editable) class="{{ $input }}"></textarea>
                    </div>
                @else
                    <dl class="grid grid-cols-2 gap-2 text-xs">
                        <dt class="text-zinc-500">PAN</dt><dd class="font-mono">{{ \App\Makers\Models\Maker::mask($maker->pan) }}</dd>
                        <dt class="text-zinc-500">Account</dt><dd class="font-mono">{{ \App\Makers\Models\Maker::mask($maker->bank_account_number) }}</dd>
                    </dl>
                @endif
                <p class="text-xs {{ $maker->hasPaymentDetails() ? 'text-emerald-700 dark:text-emerald-400' : 'text-amber-700 dark:text-amber-400' }}">{{ $maker->hasPaymentDetails() ? 'Ready for payments.' : 'Not ready for payments yet: PAN and bank details are missing.' }}</p>
            </div>

            @if ($editable)
                <button type="submit" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-bold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900" data-test="save-maker">Save</button>
            @endif
        </div>
    </form>

    {{-- A2: what they supply, at what price, and what Khilauna buys it for --}}
    @php
        $links = $maker->makerListings()->with('listing.variant.product.vertical')->get();
        $productService = app(\App\Makers\MakerProductService::class);
        $rupees = fn (int $paise) => '₹'.number_format($paise / 100, 2);
        $houseSet = $maker->sellerProfileId() !== null;
    @endphp
    <div class="{{ $card }} space-y-4" data-test="maker-products">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Products they supply</h2>
            <a href="{{ route('admin.makers.rates') }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">Rates</a>
        </div>

        @forelse ($links as $link)
            @php
                $b = $productService->breakdownFor($link->listing, (int) round((float) ($prices[$link->id] ?? $link->listing->selling_price / 100) * 100));
            @endphp
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-800" data-test="maker-product" wire:key="link-{{ $link->id }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="text-sm font-semibold text-zinc-900 dark:text-white">{{ $link->listing->variant->product->title ?? $link->listing->sku }}</p>
                        <p class="text-xs text-zinc-500">SKU {{ $link->listing->sku }} · MRP {{ $rupees($link->listing->mrp) }} · {{ $link->made_by_hand_declared_at ? 'declared made by hand' : 'no handmade declaration' }}</p>
                    </div>
                    <span class="rounded-md px-2 py-0.5 text-xs font-semibold {{ $link->approved_at ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300' : 'bg-amber-50 text-amber-800 dark:bg-amber-950/40 dark:text-amber-300' }}">{{ $link->approved_at ? 'Shows "Handmade by"' : 'Not shown as handmade yet' }}</span>
                </div>

                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="{{ $label }}">Price to the customer (₹)</label>
                        <div class="mt-1 flex gap-2">
                            <input type="number" step="1" wire:model.live.debounce.500ms="prices.{{ $link->id }}" @disabled(! $editable) class="{{ $input }} mt-0" data-test="maker-price" />
                            @if ($editable)
                                <button type="button" wire:click="savePrice({{ $link->id }})" class="shrink-0 rounded-lg bg-zinc-900 px-3 py-2 text-xs font-bold text-white dark:bg-white dark:text-zinc-900" data-test="save-maker-price">Save price</button>
                            @endif
                        </div>
                        @error('prices.'.$link->id) <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <table class="w-full text-xs" data-test="maker-payout">
                        <tr><td class="text-zinc-500">GST {{ rtrim(rtrim(number_format($b['gst_rate'], 2), '0'), '.') }}% (we pay it)</td><td class="text-right">−{{ $rupees($b['gst']) }}</td></tr>
                        <tr><td class="text-zinc-500">Khilauna fee {{ $b['fee_percent'] }}%</td><td class="text-right">−{{ $rupees($b['fee']) }}</td></tr>
                        <tr><td class="text-zinc-500">Payment gateway {{ $b['gateway_percent'] }}%</td><td class="text-right">−{{ $rupees($b['gateway']) }}</td></tr>
                        <tr><td class="text-zinc-500">GST {{ $b['gateway_gst_percent'] }}% on the gateway charge</td><td class="text-right">−{{ $rupees($b['gateway_gst']) }}</td></tr>
                        <tr><td class="text-zinc-500">Shipping{{ $b['weight_assumed'] ? ' (no weight on the product: smallest slab)' : ' ('.$b['weight_grams'].' g)' }}</td><td class="text-right">−{{ $rupees($b['shipping']) }}</td></tr>
                        <tr class="font-bold"><td class="pt-1">Khilauna buys it for</td><td class="pt-1 text-right">{{ $rupees($b['payout']) }}</td></tr>
                    </table>
                </div>

                @if ($editable)
                    <div class="mt-3 flex flex-wrap gap-3 text-xs">
                        @if ($link->approved_at)
                            <button type="button" wire:click="unapproveListing({{ $link->id }})" class="font-semibold text-zinc-600 hover:underline dark:text-zinc-300">Stop showing as handmade</button>
                        @else
                            <button type="button" wire:click="approveListing({{ $link->id }})" class="font-semibold text-emerald-700 hover:underline dark:text-emerald-400" data-test="approve-maker-product">Approve: show "Handmade by {{ $maker->group_name ?: $maker->name }}"</button>
                        @endif
                        <button type="button" wire:click="unlinkListing({{ $link->id }})" wire:confirm="Unlink this product from the maker? Orders already placed keep their record." class="font-semibold text-red-600 hover:underline">Unlink</button>
                        <span class="flex items-center gap-1">
                            <input type="number" min="1" wire:model="stockQty.{{ $link->id }}" placeholder="Qty" class="w-16 rounded border border-zinc-300 px-1 py-0.5 dark:border-zinc-700 dark:bg-zinc-800" />
                            <button type="button" wire:click="orderForStock({{ $link->id }})" class="font-semibold text-sky-700 hover:underline dark:text-sky-400" data-test="order-for-stock">Order for stock</button>
                        </span>
                    </div>
                    @error('stockQty.'.$link->id) <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                @endif
            </div>
        @empty
            <p class="text-xs text-zinc-500">No products linked yet.</p>
        @endforelse

        @if ($editable)
            <div class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/50" data-test="link-product">
                @if (! $houseSet)
                    <p class="text-xs text-amber-700 dark:text-amber-400">Choose the house seller in <a href="{{ route('admin.makers.rates') }}" wire:navigate class="font-semibold underline">Rates</a> first.</p>
                @elseif ($maker->status !== \App\Makers\Models\Maker::ACTIVE)
                    <p class="text-xs text-amber-700 dark:text-amber-400">Mark the maker active before linking products.</p>
                @else
                    <label class="{{ $label }}">Link a product of the house seller (search title or SKU)</label>
                    <input type="search" wire:model.live.debounce.400ms="listingSearch" class="{{ $input }}" data-test="listing-search" />
                    @if ($maker->tax_model === 'unregistered_handmade')
                        <label class="mt-2 flex items-start gap-2 text-xs text-zinc-700 dark:text-zinc-300">
                            <input type="checkbox" wire:model="madeByHand" class="mt-0.5 rounded" />
                            <span>The maker declared this product is mainly made by hand (needed for the GST handicraft exemption).</span>
                        </label>
                    @endif
                    <ul class="mt-2 space-y-1">
                        @foreach ($this->listingMatches() as $match)
                            <li class="flex items-center justify-between gap-2 text-xs">
                                <span>{{ $match->variant->product->title ?? '—' }} <span class="text-zinc-400">· {{ $match->sku }} · {{ $rupees($match->selling_price) }}</span></span>
                                <button type="button" wire:click="linkListing({{ $match->id }})" class="rounded-lg border border-zinc-300 px-2 py-1 font-semibold dark:border-zinc-700" data-test="link-listing">Link</button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif
    </div>

    {{-- A3: what Khilauna owes them --}}
    @php
        $balances = app(\App\Makers\MakerPurchaseService::class)->balances($maker);
        $entries = \App\Makers\Models\MakerLedgerEntry::where('maker_id', $maker->id)->latest('id')->limit(50)->get();
        $typeLabel = ['purchase' => 'Bought', 'purchase_return' => 'Returned to maker', 'payment' => 'Paid'];
    @endphp
    <div class="{{ $card }} space-y-4" data-test="maker-account">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Their account</h2>
            <a href="{{ route('admin.makers.purchase-orders.index', ['status' => 'all']) }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">Purchase orders</a>
        </div>
        <div class="grid grid-cols-3 gap-3 text-center">
            <div class="rounded-xl bg-amber-50 p-3 dark:bg-amber-950/30"><p class="text-[11px] text-amber-800 dark:text-amber-300">On hold (return window)</p><p class="text-lg font-bold" data-test="balance-on-hold">{{ $rupees($balances['on_hold']) }}</p></div>
            <div class="rounded-xl {{ $balances['due'] < 0 ? 'bg-rose-50 dark:bg-rose-950/30' : 'bg-emerald-50 dark:bg-emerald-950/30' }} p-3"><p class="text-[11px] {{ $balances['due'] < 0 ? 'text-rose-800 dark:text-rose-300' : 'text-emerald-800 dark:text-emerald-300' }}">{{ $balances['due'] < 0 ? 'They owe us (from next purchases)' : 'Due to pay now' }}</p><p class="text-lg font-bold" data-test="balance-due">{{ $rupees(abs($balances['due'])) }}</p></div>
            <div class="rounded-xl bg-zinc-50 p-3 dark:bg-zinc-800"><p class="text-[11px] text-zinc-500">Paid so far</p><p class="text-lg font-bold">{{ $rupees($balances['paid']) }}</p></div>
        </div>

        @if ($editable && $balances['due'] > 0)
            <div class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/50" data-test="record-payment">
                <p class="text-xs font-bold text-zinc-800 dark:text-zinc-200">Record a payment you sent (UPI or bank)</p>
                @unless ($maker->hasPaymentDetails())
                    <p class="mt-1 text-xs text-amber-700 dark:text-amber-400">Add their PAN and bank details above first.</p>
                @endunless
                <div class="mt-2 grid gap-2 sm:grid-cols-4">
                    <input type="number" step="0.01" wire:model="paymentAmount" placeholder="Amount ₹" class="{{ $input }} mt-0" />
                    <input type="text" wire:model="paymentUtr" placeholder="UTR / reference" class="{{ $input }} mt-0 font-mono" />
                    <input type="date" wire:model="paymentDate" class="{{ $input }} mt-0" />
                    <button type="button" wire:click="recordPayment" wire:confirm="Record this payment to the maker?" class="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-bold text-white hover:bg-emerald-700" data-test="save-payment">Record payment</button>
                </div>
                @error('payment') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
        @endif

        @if ($entries->isNotEmpty())
            <table class="w-full text-xs" data-test="maker-ledger">
                <thead class="text-left text-zinc-500"><tr><th class="pb-1">Date</th><th class="pb-1">What</th><th class="pb-1">Reference</th><th class="pb-1 text-right">Amount</th></tr></thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @foreach ($entries as $entry)
                        <tr>
                            <td class="py-1">@date($entry->paid_on ?? $entry->created_at)</td>
                            <td class="py-1">{{ $typeLabel[$entry->type] ?? $entry->type }}{{ $entry->type === 'purchase' ? ($entry->status === 'on_hold' ? ' · on hold until the return window closes (latest '.$entry->cap_at?->format('d M').')' : ' · due') : '' }}</td>
                            <td class="py-1 font-mono">
                                @if ($entry->document_number && $canManage)
                                    <a href="{{ route('admin.makers.debit-note', $entry) }}" target="_blank" class="text-sky-700 hover:underline dark:text-sky-400">{{ $entry->document_number }}</a>
                                @elseif ($entry->purchase_order_id)
                                    <a href="{{ route('admin.makers.purchase-orders.show', $entry->purchase_order_id) }}" wire:navigate class="text-sky-700 hover:underline dark:text-sky-400">{{ $entry->purchaseOrder?->voucher_number ?? $entry->purchaseOrder?->number }}</a>
                                @else
                                    {{ $entry->utr }}
                                @endif
                            </td>
                            <td class="py-1 text-right {{ $entry->amount_paise < 0 ? 'text-rose-700 dark:text-rose-400' : '' }}">{{ $entry->amount_paise < 0 ? '−' : '' }}{{ $rupees(abs($entry->amount_paise)) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- A2: the maker's page for customers --}}
    <div class="{{ $card }} space-y-3" data-test="maker-story">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Their story (shown on their page)</h2>
            @if ($maker->slug && $links->whereNotNull('approved_at')->isNotEmpty())
                <a href="{{ route('makers.show', $maker->slug) }}" target="_blank" class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">Open their page</a>
            @endif
        </div>
        <textarea wire:model="story" rows="4" maxlength="3000" @disabled(! $editable) placeholder="Who they are, where they work, how they make each piece." class="{{ $input }}"></textarea>
        @if ($maker->story_photo)
            <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($maker->story_photo) }}" alt="" class="h-32 rounded-lg object-cover">
        @endif
        @if ($editable)
            <input type="file" wire:model="storyPhoto" accept="image/*" class="block text-xs" />
            @error('storyPhoto') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
            <p class="text-xs text-zinc-500">Use a photo only with the maker's agreement.</p>
            <button type="button" wire:click="saveStory" class="rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-bold text-white dark:bg-white dark:text-zinc-900" data-test="save-story">Save story</button>
        @endif
    </div>

    <div class="{{ $card }}" data-test="maker-consents">
        <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Consent record</h2>
        <ul class="mt-3 space-y-3 text-xs">
            @foreach ($maker->consents as $consent)
                <li class="rounded-lg border border-zinc-100 p-3 dark:border-zinc-800">
                    <p class="font-semibold {{ $consent->action === 'withdrawn' ? 'text-red-700 dark:text-red-400' : 'text-zinc-900 dark:text-white' }}">
                        {{ $consent->action === 'withdrawn' ? 'Withdrew consent' : 'Gave consent' }} · {{ \App\Makers\Models\MakerConsent::CHANNELS[$consent->channel] ?? $consent->channel }} · @datetime($consent->created_at)
                    </p>
                    @if ($consent->wording)
                        <p class="mt-1 text-zinc-600 dark:text-zinc-400" lang="{{ $consent->language }}">“{{ $consent->wording }}” <span class="text-zinc-400">(version {{ $consent->wording_version }})</span></p>
                    @endif
                    <p class="mt-1 text-zinc-400">
                        @if ($consent->recorded_by_admin_id) Recorded by admin #{{ $consent->recorded_by_admin_id }} @endif
                        @if ($consent->ip) From {{ $consent->ip }} @endif
                        @if ($consent->proof_path) · <a href="{{ route('admin.makers.file', [$maker, 'consent', $consent->id]) }}" target="_blank" class="font-semibold text-sky-700 hover:underline dark:text-sky-400">Signed form</a> @endif
                    </p>
                </li>
            @endforeach
        </ul>
    </div>

    @if ($editable)
        <div class="rounded-2xl border border-red-200 bg-red-50/40 p-6 dark:border-red-900/50 dark:bg-red-950/20" data-test="maker-withdraw">
            <h2 class="text-sm font-bold text-red-800 dark:text-red-300">The maker wants to stop</h2>
            <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-400">Records the withdrawal and deletes their personal details, payment details and photos. Their name, mobile and consent record stay as proof.</p>
            <div class="mt-3 flex flex-wrap items-center gap-3 text-xs">
                <select wire:model="withdrawChannel" class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white">
                    @foreach (\App\Makers\Models\MakerConsent::CHANNELS as $value => $channelLabel)
                        @continue($value === 'web_form')
                        <option value="{{ $value }}">They asked by: {{ $channelLabel }}</option>
                    @endforeach
                </select>
                <label class="flex items-center gap-2"><input type="checkbox" wire:model="confirmWithdraw" class="rounded" /> I understand their details are deleted</label>
                <button type="button" wire:click="withdraw" class="rounded-lg bg-red-600 px-3 py-1.5 font-bold text-white hover:bg-red-700" data-test="withdraw-maker">Withdraw consent</button>
            </div>
            @error('confirmWithdraw') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
        </div>
    @endif
</div>
