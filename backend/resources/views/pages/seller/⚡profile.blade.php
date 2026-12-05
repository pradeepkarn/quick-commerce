<?php

use App\Models\SellerProfile;
use App\Models\User;
use App\Sellers\Data\SellerBusinessDetails;
use App\Sellers\Services\SellerBusinessDetailsService;
use App\Sellers\Support\SellerBusinessRules;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.seller')] #[Title('Merchant Profile')] class extends Component {
    use WithFileUploads;

    public string $store_name = '';
    public string $store_slug = '';
    public string $description = '';

    public string $support_email = '';
    public string $support_phone = '';

    public mixed $logo = null;
    public mixed $banner = null;
    public ?string $existing_logo_path = null;
    public ?string $existing_banner_path = null;

    /**
     * Business details (docs/prompts/seller-snapshot.md): editable only after an admin unlocks them.
     * The account number starts blank: left blank, the current account stays.
     *
     * @var array<string, string>
     */
    public array $biz = [];

    public function mount(): void
    {
        /** @var User $user */
        $user = Auth::user();
        $p = $user->sellerProfile;

        if (! $p) {
            $this->redirect(route('seller.apply'), navigate: true);

            return;
        }

        $this->store_name = $p->store_name;
        $this->store_slug = $p->store_slug;
        $this->description = $p->description ?? '';
        $this->existing_logo_path = $p->logo_path;
        $this->existing_banner_path = $p->banner_path;

        $this->support_email = $p->support_email;
        $this->support_phone = $p->support_phone;

        $this->fillBusinessForm($p);
    }

    protected function fillBusinessForm(SellerProfile $p): void
    {
        $this->biz = [
            ...array_map(fn ($v) => (string) $v, SellerBusinessDetails::fromProfile($p)->toArray()),
            'bank_account_number' => '',
            'bank_account_number_confirmation' => '',
        ];
    }

    #[Computed]
    public function profile(): SellerProfile
    {
        /** @var User $user */
        $user = Auth::user();

        /** @var SellerProfile */
        return $user->sellerProfile()->firstOrFail();
    }

    #[Computed]
    public function unshippedOrders(): int
    {
        return app(SellerBusinessDetailsService::class)->unshippedOrderCount($this->profile);
    }

    public function saveBusinessDetails(SellerBusinessDetailsService $service): void
    {
        $profile = $this->profile;

        if (! $profile->canEditBusinessDetails()) {
            $this->addError('biz.legal_name', 'Your business details are locked. Ask support to unlock them for a change.');

            return;
        }

        // A blank account number keeps the current account
        if (trim($this->biz['bank_account_number'] ?? '') === '' && trim($this->biz['bank_account_number_confirmation'] ?? '') === '') {
            $this->biz['bank_account_number'] = $this->biz['bank_account_number_confirmation'] = (string) $profile->bank_account_number;
        }

        foreach (['pan', 'gstin', 'ifsc'] as $code) {
            $this->biz[$code] = strtoupper(str_replace(' ', '', trim($this->biz[$code] ?? '')));
        }

        $rules = [];
        foreach (SellerBusinessRules::validation() as $field => $fieldRules) {
            $rules['biz.'.$field] = $fieldRules;
        }
        $names = [];
        foreach (SellerBusinessDetails::FIELDS as $field) {
            $names['biz.'.$field] = mb_strtolower(SellerBusinessDetails::label($field));
        }
        $this->validate($rules, [
            'biz.pan.regex' => 'Enter a PAN like ABCDE1234F.',
            'biz.gstin.regex' => 'Enter a 15-character GSTIN like 27ABCDE1234F1Z5.',
            'biz.ifsc.regex' => 'Enter an IFSC like HDFC0001234.',
            'biz.bank_account_number.regex' => 'Enter 9 to 18 digits.',
            'biz.pickup_postal_code.regex' => 'Enter a 6-digit PIN code.',
        ], $names);

        /** @var User $user */
        $user = Auth::user();

        try {
            $changed = $service->update($profile, SellerBusinessDetails::fromArray($this->biz), $user);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('biz.'.$field, $messages[0]);
            }

            return;
        } catch (DomainException $e) {
            $this->addError('biz.legal_name', $e->getMessage());

            return;
        }

        unset($this->profile, $this->unshippedOrders);
        $this->fillBusinessForm($this->profile);

        session()->flash('biz_status', $changed === []
            ? 'Nothing changed. Your business details are locked again.'
            : 'Business details saved and locked again. New orders use them; orders you already have keep the old details.');
    }

    public function updateStoreProfile(): void
    {
        $this->validate([
            'store_name' => ['required', 'string', 'min:2', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'support_email' => ['required', 'string', 'email', 'max:255'],
            'support_phone' => ['required', 'string', 'max:20'],
            'logo' => ['nullable', 'image', 'max:2048'],
            'banner' => ['nullable', 'image', 'max:4096'],
        ]);

        /** @var User $user */
        $user = Auth::user();
        /** @var SellerProfile $profile */
        $profile = $user->sellerProfile;

        $logoPath = $profile->logo_path;
        if ($this->logo) {
            if ($logoPath && Storage::disk('public')->exists($logoPath)) {
                Storage::disk('public')->delete($logoPath);
            }
            $logoPath = $this->logo->store('seller-logos', 'public');
            $this->existing_logo_path = $logoPath;
            $this->logo = null;
        }

        $bannerPath = $profile->banner_path;
        if ($this->banner) {
            if ($bannerPath && Storage::disk('public')->exists($bannerPath)) {
                Storage::disk('public')->delete($bannerPath);
            }
            $bannerPath = $this->banner->store('seller-banners', 'public');
            $this->existing_banner_path = $bannerPath;
            $this->banner = null;
        }

        // The store web address never changes; business details change only through saveBusinessDetails()
        $profile->update([
            'store_name' => $this->store_name,
            'description' => $this->description,
            'support_email' => $this->support_email,
            'support_phone' => $this->support_phone,
            'logo_path' => $logoPath,
            'banner_path' => $bannerPath,
        ]);

        session()->flash('status', 'Merchant profile information updated successfully.');
    }
}; ?>

<div class="space-y-6">
    <div>
        <h2 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Merchant Profile</h2>
        <p class="text-sm text-zinc-500 dark:text-zinc-400">Manage your store appearance, contact information, and warehouse pickup location.</p>
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-900/50 dark:bg-green-950/30 dark:text-green-300">
            {{ session('status') }}
        </div>
    @endif

    <form wire:submit="updateStoreProfile" class="space-y-6">
        <!-- Brand & Store Identity -->
        <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
            <h3 class="text-base font-semibold text-zinc-900 dark:text-white">Store Identity</h3>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">The store web address never changes once approved.</p>

            <div class="mt-6 grid grid-cols-1 gap-5 sm:grid-cols-2">
                <div>
                    <label for="store_name" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Business Name *</label>
                    <input wire:model="store_name" type="text" id="store_name" required
                           class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                    @error('store_name') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="store_slug" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Store URL Slug (Read-Only)</label>
                    <input wire:model="store_slug" type="text" id="store_slug" disabled readonly
                           class="mt-1 block w-full rounded-lg border border-zinc-200 bg-zinc-100 px-3 py-2 text-sm text-zinc-500 cursor-not-allowed dark:border-zinc-700 dark:bg-zinc-800/60 dark:text-zinc-400" />
                    <p class="mt-1 text-xs text-zinc-400">Locked after approval</p>
                </div>

                <div class="sm:col-span-2">
                    <label for="description" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Store Description</label>
                    <textarea wire:model="description" id="description" rows="3"
                              class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"></textarea>
                    @error('description') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
            </div>

            <!-- Media: Logo & Banner -->
            <div class="mt-6 grid grid-cols-1 gap-5 sm:grid-cols-2 pt-6 border-t border-zinc-100 dark:border-zinc-800">
                <div>
                    <label class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Store Logo</label>
                    @if ($logo && $logo->isPreviewable())
                        <div class="mt-2 flex items-center gap-3">
                            <img src="{{ $logo->temporaryUrl() }}" alt="New Logo Preview" class="size-14 rounded-lg object-cover border border-zinc-200 dark:border-zinc-700" />
                            <span class="text-xs text-zinc-500">New logo selected</span>
                        </div>
                    @elseif ($existing_logo_path)
                        <div class="mt-2 flex items-center gap-3">
                            <img src="{{ Storage::disk('public')->url($existing_logo_path) }}" alt="Logo" class="size-14 rounded-lg object-cover border border-zinc-200 dark:border-zinc-700" />
                        </div>
                    @endif
                    <input wire:model="logo" type="file" accept="image/*" class="mt-2 block w-full text-xs text-zinc-500 file:mr-4 file:py-1.5 file:px-3 file:rounded-md file:border-0 file:text-xs file:font-semibold file:bg-zinc-100 file:text-zinc-700 hover:file:bg-zinc-200 dark:file:bg-zinc-800 dark:file:text-zinc-300" />
                    @error('logo') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Store Banner</label>
                    @if ($banner && $banner->isPreviewable())
                        <div class="mt-2">
                            <img src="{{ $banner->temporaryUrl() }}" alt="New Banner Preview" class="h-14 w-full max-w-xs rounded-lg object-cover border border-zinc-200 dark:border-zinc-700" />
                            <span class="text-xs text-zinc-500">New banner selected</span>
                        </div>
                    @elseif ($existing_banner_path)
                        <div class="mt-2">
                            <img src="{{ Storage::disk('public')->url($existing_banner_path) }}" alt="Banner" class="h-14 w-full max-w-xs rounded-lg object-cover border border-zinc-200 dark:border-zinc-700" />
                        </div>
                    @endif
                    <input wire:model="banner" type="file" accept="image/*" class="mt-2 block w-full text-xs text-zinc-500 file:mr-4 file:py-1.5 file:px-3 file:rounded-md file:border-0 file:text-xs file:font-semibold file:bg-zinc-100 file:text-zinc-700 hover:file:bg-zinc-200 dark:file:bg-zinc-800 dark:file:text-zinc-300" />
                    @error('banner') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
            </div>
        </div>

        <!-- Contact & Pickup Address -->
        <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
            <h3 class="text-base font-semibold text-zinc-900 dark:text-white">Support Contact</h3>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">How customers and our team reach you about orders.</p>

            <div class="mt-6 grid grid-cols-1 gap-5 sm:grid-cols-2">
                <div>
                    <label for="support_email" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Support Email *</label>
                    <input wire:model="support_email" type="email" id="support_email" required
                           class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                    @error('support_email') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="support_phone" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Support Phone *</label>
                    <input wire:model="support_phone" type="text" id="support_phone" required
                           class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                    @error('support_phone') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

            </div>
        </div>

        {{-- Phones: Save stays in reach at the bottom of this long form --}}
        <div class="flex justify-end max-md:sticky max-md:z-20 max-md:bottom-[calc(4.5rem+env(safe-area-inset-bottom))] max-md:-mx-4 max-md:border-t max-md:border-zinc-200 max-md:bg-zinc-100/95 max-md:px-4 max-md:py-3 max-md:backdrop-blur max-md:dark:border-zinc-800 max-md:dark:bg-zinc-950/95 max-md:[&>button]:w-full max-md:[&>button]:py-3 max-md:[&>button]:text-sm">
            <button type="submit" data-test="save-store-profile-button" class="rounded-lg bg-zinc-900 px-6 py-2.5 text-sm font-semibold text-white shadow-xs hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100 transition">
                <span wire:loading.remove wire:target="updateStoreProfile">Save Merchant Profile</span>
                <span wire:loading wire:target="updateStoreProfile">Saving...</span>
            </button>
        </div>
    </form>

    <!-- Business details: locked until an admin unlocks them for one change -->
    <div id="business-details" class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900" data-test="business-details">
        @php
            $p = $this->profile;
            $unlocked = $p->canEditBusinessDetails();
        @endphp
        <h3 class="text-base font-semibold text-zinc-900 dark:text-white">Business Details</h3>
        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Legal name, tax numbers, bank account and pickup address. Each order keeps the details it was placed with, so changes apply to new orders only.</p>

        @if (session('biz_status'))
            <div class="mt-4 rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800 dark:border-green-900/50 dark:bg-green-950/30 dark:text-green-300">{{ session('biz_status') }}</div>
        @endif

        @if ($unlocked)
            <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-amber-200" data-test="business-unlocked">
                Unlocked for one change until @datetime($p->details_edit_until). Saving locks them again. Your email (your login) cannot be changed here.
                @if ($this->unshippedOrders > 0)
                    <strong class="block pt-1" data-test="unshipped-warning">You have {{ $this->unshippedOrders }} {{ \Illuminate\Support\Str::plural('order', $this->unshippedOrders) }} not yet shipped. They are still collected from the address they were placed with.</strong>
                @endif
                <span class="block pt-1">A new bank account is paid only after our team checks it.</span>
            </div>

            <form wire:submit="saveBusinessDetails" class="mt-5 space-y-5">
                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label for="biz-legal_name" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Legal name (as on PAN / GST) *</label>
                        <input wire:model="biz.legal_name" type="text" id="biz-legal_name" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('biz.legal_name') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="biz-business_type" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Business type *</label>
                        <select wire:model="biz.business_type" id="biz-business_type" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white">
                            @foreach (SellerBusinessRules::BUSINESS_TYPES as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('biz.business_type') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="biz-pan" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">PAN *</label>
                        <input wire:model="biz.pan" type="text" id="biz-pan" maxlength="10" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('biz.pan') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div class="sm:col-span-2">
                        <label for="biz-gstin" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">GSTIN (leave blank if not registered)</label>
                        <input wire:model="biz.gstin" type="text" id="biz-gstin" maxlength="15" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('biz.gstin') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div class="sm:col-span-2">
                        <label for="biz-bank_account_holder" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Bank account holder *</label>
                        <input wire:model="biz.bank_account_holder" type="text" id="biz-bank_account_holder" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('biz.bank_account_holder') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="biz-bank_account_number" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">New account number (blank keeps the current one)</label>
                        <input wire:model="biz.bank_account_number" type="password" id="biz-bank_account_number" autocomplete="off" inputmode="numeric" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('biz.bank_account_number') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="biz-bank_account_number_confirmation" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Type the new account number again</label>
                        <input wire:model="biz.bank_account_number_confirmation" type="text" id="biz-bank_account_number_confirmation" autocomplete="off" inputmode="numeric" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('biz.bank_account_number_confirmation') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="biz-ifsc" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">IFSC *</label>
                        <input wire:model="biz.ifsc" type="text" id="biz-ifsc" maxlength="11" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('biz.ifsc') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div class="sm:col-span-2">
                        <label for="biz-pickup_address_line1" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Pickup address line 1 *</label>
                        <input wire:model="biz.pickup_address_line1" type="text" id="biz-pickup_address_line1" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('biz.pickup_address_line1') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div class="sm:col-span-2">
                        <label for="biz-pickup_address_line2" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Pickup address line 2</label>
                        <input wire:model="biz.pickup_address_line2" type="text" id="biz-pickup_address_line2" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('biz.pickup_address_line2') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="biz-pickup_city" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">City *</label>
                        <input wire:model="biz.pickup_city" type="text" id="biz-pickup_city" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('biz.pickup_city') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="biz-pickup_state" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">State *</label>
                        <input wire:model="biz.pickup_state" type="text" id="biz-pickup_state" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('biz.pickup_state') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="biz-pickup_postal_code" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">PIN code *</label>
                        <input wire:model="biz.pickup_postal_code" type="text" id="biz-pickup_postal_code" maxlength="6" inputmode="numeric" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('biz.pickup_postal_code') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div class="flex justify-end">
                    <button type="submit" data-test="save-business-details" class="rounded-lg bg-zinc-900 px-6 py-2.5 text-sm font-semibold text-white shadow-xs hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100 transition">
                        <span wire:loading.remove wire:target="saveBusinessDetails">Save business details</span>
                        <span wire:loading wire:target="saveBusinessDetails">Saving...</span>
                    </button>
                </div>
            </form>
        @else
            @php
                $account = (string) $p->bank_account_number;
                $pan = (string) $p->pan;
            @endphp
            <dl class="mt-5 grid grid-cols-1 gap-4 text-sm sm:grid-cols-2" data-test="business-locked">
                <div><dt class="text-xs text-zinc-500 dark:text-zinc-400">Legal name</dt><dd class="mt-1 font-medium text-zinc-900 dark:text-white">{{ $p->legal_name ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500 dark:text-zinc-400">Business type</dt><dd class="mt-1 font-medium text-zinc-900 dark:text-white">{{ SellerBusinessRules::BUSINESS_TYPES[$p->business_type] ?? ucfirst((string) $p->business_type) }}</dd></div>
                <div><dt class="text-xs text-zinc-500 dark:text-zinc-400">PAN</dt><dd class="mt-1 font-medium text-zinc-900 dark:text-white">{{ $pan !== '' ? '••••••'.substr($pan, -4) : '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500 dark:text-zinc-400">GSTIN</dt><dd class="mt-1 font-medium text-zinc-900 dark:text-white">{{ $p->gstin ?: 'Not registered' }}</dd></div>
                <div><dt class="text-xs text-zinc-500 dark:text-zinc-400">Bank account</dt><dd class="mt-1 font-medium text-zinc-900 dark:text-white">{{ $p->bank_account_holder }} · {{ $account !== '' ? '•••• '.substr($account, -4) : '—' }} · {{ $p->ifsc }}</dd></div>
                <div><dt class="text-xs text-zinc-500 dark:text-zinc-400">Pickup address</dt><dd class="mt-1 font-medium text-zinc-900 dark:text-white" data-test="pickup-locked">{{ collect([$p->pickup_address_line1, $p->pickup_address_line2, $p->pickup_city, $p->pickup_state, $p->pickup_postal_code])->filter()->implode(', ') }}</dd></div>
            </dl>
            <p class="mt-4 text-xs text-zinc-500 dark:text-zinc-400">To change any of these, contact support. They unlock your business details for one change.</p>
        @endif
    </div>
</div>
