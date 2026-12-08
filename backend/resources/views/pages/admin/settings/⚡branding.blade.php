<?php

use App\Branding\Contracts\BrandingLookupInterface;
use App\Branding\DTOs\BrandingData;
use App\Branding\Models\BrandingSetting;
use App\Branding\Services\AppThemeService;
use App\Branding\Services\BrandingService;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.admin')] #[Title('Marketplace Branding Settings')] class extends Component {
    use WithFileUploads;

    public string $marketplace_name = '';
    public string $short_name = '';
    public string $seller_area_name = '';
    public string $admin_area_name = '';
    public string $support_email = '';

    /**
     * Temporary upload holders per slot.
     * @var array<string, mixed>
     */
    public array $uploads = [];

    /**
     * Track active tab: 'general', 'logos', or 'appearance'.
     */
    public string $activeTab = 'general';

    public string $theme_primary = AppThemeService::DEFAULT_PRIMARY;
    public string $theme_accent = AppThemeService::DEFAULT_ACCENT;
    public string $theme_header_style = 'solid';
    public ?int $theme_version = null;

    /** Scheduled theme dates, entered in IST (datetime-local). */
    public string $schedule_starts_at = '';

    public string $schedule_ends_at = '';

    public function mount(): void
    {
        $this->authorize(AdminPermissions::BRANDING_VIEW);

        $this->loadSettings();
        $this->loadTheme();
    }

    public function loadTheme(): void
    {
        /** @var AppThemeService $themes */
        $themes = app(AppThemeService::class);
        $active = $themes->activeTheme();

        if ($active) {
            $this->theme_primary = $active->primary_hex;
            $this->theme_accent = $active->accent_hex;
            $this->theme_header_style = $active->header_style;
            $this->theme_version = $active->version;
        } else {
            $this->theme_primary = AppThemeService::DEFAULT_PRIMARY;
            $this->theme_accent = AppThemeService::DEFAULT_ACCENT;
            $this->theme_header_style = 'solid';
            $this->theme_version = null;
        }
    }

    public function loadSettings(): void
    {
        /** @var BrandingService $branding */
        $branding = app(BrandingService::class);
        $settings = $branding->getSettings();

        $this->marketplace_name = $settings->marketplaceName;
        $this->short_name = $settings->shortName;
        $this->seller_area_name = $settings->sellerAreaName;
        $this->admin_area_name = $settings->adminAreaName;
        $this->support_email = $settings->supportEmail ?? '';
    }

    public function saveGeneral(): void
    {
        $this->authorize(AdminPermissions::BRANDING_MANAGE);

        $validated = $this->validate([
            'marketplace_name' => ['required', 'string', 'max:100'],
            'short_name' => ['nullable', 'string', 'max:50'],
            'seller_area_name' => ['nullable', 'string', 'max:100'],
            'admin_area_name' => ['nullable', 'string', 'max:100'],
            'support_email' => ['nullable', 'email', 'max:150'],
        ]);

        /** @var BrandingService $branding */
        $branding = app(BrandingService::class);
        $setting = $branding->updateGeneralSettings($validated);

        AdminActivityLogger::log('branding.general_updated', $setting, [
            'marketplace_name' => $this->marketplace_name,
            'short_name' => $this->short_name,
            'seller_area_name' => $this->seller_area_name,
            'admin_area_name' => $this->admin_area_name,
            'support_email' => $this->support_email,
        ]);

        session()->flash('status', 'General branding settings updated successfully.');
    }

    public function saveLogo(string $slot): void
    {
        $this->authorize(AdminPermissions::BRANDING_MANAGE);

        if (! isset($this->uploads[$slot]) || ! $this->uploads[$slot]) {
            throw ValidationException::withMessages([
                "uploads.{$slot}" => 'Please select an image file to upload.',
            ]);
        }

        $file = $this->uploads[$slot];

        /** @var BrandingService $branding */
        $branding = app(BrandingService::class);
        $storedPath = $branding->uploadLogo($slot, $file);

        $setting = BrandingSetting::first();
        AdminActivityLogger::log('branding.logo_uploaded', $setting, [
            'slot' => $slot,
            'path' => $storedPath,
        ]);

        unset($this->uploads[$slot]);

        session()->flash('status', 'Logo updated successfully for '.str_replace('_', ' ', $slot).'.');
    }

    public function resetLogo(string $slot): void
    {
        $this->authorize(AdminPermissions::BRANDING_MANAGE);

        /** @var BrandingService $branding */
        $branding = app(BrandingService::class);
        $branding->resetLogo($slot);

        $setting = BrandingSetting::first();
        AdminActivityLogger::log('branding.logo_reset', $setting, [
            'slot' => $slot,
        ]);

        unset($this->uploads[$slot]);

        session()->flash('status', 'Logo reset to default for '.str_replace('_', ' ', $slot).'.');
    }

    public function clearUpload(string $slot): void
    {
        unset($this->uploads[$slot]);
    }

    public function applyPreset(string $presetKey): void
    {
        /** @var AppThemeService $themes */
        $themes = app(AppThemeService::class);
        foreach ($themes->presets() as $preset) {
            if ($preset['key'] === $presetKey) {
                $this->theme_primary = $preset['primary'];
                $this->theme_accent = $preset['accent'];
                $this->theme_header_style = $preset['headerStyle'];
                $this->resetValidation(['theme_primary', 'theme_accent', 'theme_header_style']);
                return;
            }
        }
    }

    public function publishTheme(): void
    {
        $this->authorize(AdminPermissions::BRANDING_MANAGE);

        $this->validate([
            'theme_primary' => ['required', 'regex:/^#?[0-9A-Fa-f]{6}$/'],
            'theme_accent' => ['required', 'regex:/^#?[0-9A-Fa-f]{6}$/'],
            'theme_header_style' => ['required', 'in:solid,gradient,pattern'],
        ]);

        /** @var AppThemeService $themes */
        $themes = app(AppThemeService::class);

        try {
            $theme = $themes->publish(
                $this->theme_primary,
                $this->theme_accent,
                $this->theme_header_style,
                Auth::guard('admin')->id() ? (int) Auth::guard('admin')->id() : null,
            );
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'theme_primary' => $e->getMessage(),
            ]);
        }

        $this->theme_primary = $theme->primary_hex;
        $this->theme_accent = $theme->accent_hex;
        $this->theme_header_style = $theme->header_style;
        $this->theme_version = $theme->version;

        AdminActivityLogger::log('branding.theme_published', $theme, [
            'primary_hex' => $theme->primary_hex,
            'accent_hex' => $theme->accent_hex,
            'header_style' => $theme->header_style,
            'version' => $theme->version,
        ]);

        session()->flash('status', "Customer app theme v{$theme->version} published.");
    }

    public function resetTheme(): void
    {
        $this->authorize(AdminPermissions::BRANDING_MANAGE);

        /** @var AppThemeService $themes */
        $themes = app(AppThemeService::class);
        $previous = $themes->activeTheme();
        $themes->resetToDefault();

        $this->loadTheme();

        AdminActivityLogger::log('branding.theme_reset', $previous, []);

        session()->flash('status', 'Customer app theme reset to default.');
    }
    public function scheduleTheme(): void
    {
        $this->authorize(AdminPermissions::BRANDING_MANAGE);

        $this->validate([
            'theme_primary' => ['required', 'regex:/^#?[0-9A-Fa-f]{6}$/'],
            'theme_accent' => ['required', 'regex:/^#?[0-9A-Fa-f]{6}$/'],
            'theme_header_style' => ['required', 'in:solid,gradient,pattern'],
            'schedule_starts_at' => ['required', 'date'],
            'schedule_ends_at' => ['required', 'date'],
        ], [
            'schedule_starts_at.required' => 'Pick when the theme starts.',
            'schedule_ends_at.required' => 'Pick when the theme ends.',
        ]);

        $tz = (string) config('app.display_timezone', 'Asia/Kolkata');
        /** @var AppThemeService $themes */
        $themes = app(AppThemeService::class);

        try {
            $theme = $themes->schedule(
                $this->theme_primary,
                $this->theme_accent,
                $this->theme_header_style,
                \Carbon\CarbonImmutable::parse($this->schedule_starts_at, $tz)->utc(),
                \Carbon\CarbonImmutable::parse($this->schedule_ends_at, $tz)->utc(),
                Auth::guard('admin')->id() ? (int) Auth::guard('admin')->id() : null,
            );
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['schedule_starts_at' => $e->getMessage()]);
        }

        AdminActivityLogger::log('branding.theme_scheduled', $theme, [
            'primary_hex' => $theme->primary_hex,
            'accent_hex' => $theme->accent_hex,
            'header_style' => $theme->header_style,
            'starts_at' => $theme->starts_at?->toIso8601String(),
            'ends_at' => $theme->ends_at?->toIso8601String(),
        ]);

        $this->schedule_starts_at = '';
        $this->schedule_ends_at = '';
        $this->loadTheme();
        session()->flash('status', 'Theme scheduled. The app switches to it at the start and back afterwards.');
    }

    public function deleteSchedule(int $id): void
    {
        $this->authorize(AdminPermissions::BRANDING_MANAGE);

        $theme = \App\Branding\Models\AppTheme::query()->whereNotNull('starts_at')->findOrFail($id);
        AdminActivityLogger::log('branding.theme_schedule_deleted', $theme, []);
        app(AppThemeService::class)->deleteSchedule($theme);

        session()->flash('status', 'Scheduled theme deleted.');
    }
}; ?>

<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between border-b border-zinc-200 pb-5 dark:border-zinc-800">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Branding & White-Label Settings</h1>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">
                Customize marketplace names, logos for all dashboard areas, email branding, and favicons.
            </p>
        </div>
        <div class="flex items-center gap-2">
            <span class="inline-flex items-center rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-600/20 dark:bg-emerald-950/40 dark:text-emerald-300">
                Live Deployment: {{ brand_name() }}
            </span>
        </div>
    </div>

    @if (session('status'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm font-medium text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-300">
            {{ session('status') }}
        </div>
    @endif

    <!-- Navigation Tabs -->
    <div class="flex border-b border-zinc-200 dark:border-zinc-800 gap-6">
        <button type="button"
                wire:click="$set('activeTab', 'general')"
                class="pb-3 text-sm font-semibold transition border-b-2 cursor-pointer {{ $activeTab === 'general' ? 'border-zinc-900 text-zinc-900 dark:border-white dark:text-white' : 'border-transparent text-zinc-500 hover:text-zinc-700 dark:text-zinc-400 dark:hover:text-zinc-200' }}">
            Marketplace Names & Identity
        </button>
        <button type="button"
                wire:click="$set('activeTab', 'logos')"
                class="pb-3 text-sm font-semibold transition border-b-2 cursor-pointer {{ $activeTab === 'logos' ? 'border-zinc-900 text-zinc-900 dark:border-white dark:text-white' : 'border-transparent text-zinc-500 hover:text-zinc-700 dark:text-zinc-400 dark:hover:text-zinc-200' }}">
            Logos & Favicon
        </button>
        <button type="button"
                wire:click="$set('activeTab', 'appearance')"
                class="pb-3 text-sm font-semibold transition border-b-2 cursor-pointer {{ $activeTab === 'appearance' ? 'border-zinc-900 text-zinc-900 dark:border-white dark:text-white' : 'border-transparent text-zinc-500 hover:text-zinc-700 dark:text-zinc-400 dark:hover:text-zinc-200' }}">
            Appearance
        </button>
    </div>

    <!-- Tab 1: Marketplace Names & Identity -->
    @if ($activeTab === 'general')
        <form wire:submit="saveGeneral" class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-6">
            <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                <div>
                    <label for="marketplace_name" class="block text-xs font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-400">
                        Marketplace Name <span class="text-red-500">*</span>
                    </label>
                    <input type="text"
                           id="marketplace_name"
                           wire:model="marketplace_name"
                           class="mt-1.5 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 placeholder-zinc-400 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"
                           placeholder="e.g. WaahShop"
                           required />
                    <p class="mt-1 text-xs text-zinc-500">The primary brand name displayed across storefronts, emails, and footers.</p>
                    @error('marketplace_name') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label for="short_name" class="block text-xs font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-400">
                        Short Name / Monogram
                    </label>
                    <input type="text"
                           id="short_name"
                           wire:model="short_name"
                           class="mt-1.5 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 placeholder-zinc-400 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"
                           placeholder="e.g. WaahShop" />
                    <p class="mt-1 text-xs text-zinc-500">Shortened label used in compact mobile bars and icons.</p>
                    @error('short_name') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label for="seller_area_name" class="block text-xs font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-400">
                        Seller Area Name
                    </label>
                    <input type="text"
                           id="seller_area_name"
                           wire:model="seller_area_name"
                           class="mt-1.5 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 placeholder-zinc-400 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"
                           placeholder="Default: {Name} Seller Center" />
                    <p class="mt-1 text-xs text-zinc-500">Defaults to "{Marketplace Name} Seller Center" if left blank.</p>
                    @error('seller_area_name') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label for="admin_area_name" class="block text-xs font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-400">
                        Admin Area Name
                    </label>
                    <input type="text"
                           id="admin_area_name"
                           wire:model="admin_area_name"
                           class="mt-1.5 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 placeholder-zinc-400 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"
                           placeholder="Default: {Name} Admin Panel" />
                    <p class="mt-1 text-xs text-zinc-500">Defaults to "{Marketplace Name} Admin Panel" if left blank.</p>
                    @error('admin_area_name') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </div>

                <div class="md:col-span-2">
                    <label for="support_email" class="block text-xs font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-400">
                        Marketplace Support Email (Optional)
                    </label>
                    <input type="email"
                           id="support_email"
                           wire:model="support_email"
                           class="mt-1.5 block w-full max-w-md rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 placeholder-zinc-400 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"
                           placeholder="support@example.com" />
                    @error('support_email') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </div>
            </div>

            <div class="flex justify-end pt-4 border-t border-zinc-200 dark:border-zinc-800">
                <button type="submit"
                        class="inline-flex items-center gap-2 rounded-lg bg-zinc-900 px-4 py-2 text-xs font-semibold text-white shadow-xs hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200 transition cursor-pointer">
                    Save Changes
                </button>
            </div>
        </form>
    @endif

    <!-- Tab 2: Logos & Favicon -->
    @if ($activeTab === 'logos')
        @php
            $branding = app(\App\Branding\Contracts\BrandingLookupInterface::class)->getSettings();
            $logoSections = [
                'default' => [
                    'title' => 'Default Marketplace Logo',
                    'desc' => 'Primary fallback logo used when an area-specific logo is not uploaded.',
                    'slots' => ['default_logo_light' => 'Light Background', 'default_logo_dark' => 'Dark Background'],
                ],
                'storefront' => [
                    'title' => 'Storefront Header Logo',
                    'desc' => 'Displayed on public catalog, product pages, and checkout navigation.',
                    'slots' => ['storefront_logo_light' => 'Light Background', 'storefront_logo_dark' => 'Dark Background'],
                ],
                'customer' => [
                    'title' => 'Customer Dashboard Logo',
                    'desc' => 'Displayed in the customer account area sidebar and mobile navigation drawer.',
                    'slots' => ['customer_logo_light' => 'Light Background', 'customer_logo_dark' => 'Dark Background'],
                ],
                'seller' => [
                    'title' => 'Seller Center Logo',
                    'desc' => 'Displayed in the seller onboarding, orders, and product management portal.',
                    'slots' => ['seller_logo_light' => 'Light Background', 'seller_logo_dark' => 'Dark Background'],
                ],
                'admin' => [
                    'title' => 'Admin Panel Logo',
                    'desc' => 'Displayed on the admin login screen, sidebar header, and admin navigation.',
                    'slots' => ['admin_logo_light' => 'Light Background', 'admin_logo_dark' => 'Dark Background'],
                ],
                'email' => [
                    'title' => 'Email Header Logo',
                    'desc' => 'Displayed at the top of customer, seller, and staff transactional emails (Light background only).',
                    'slots' => ['email_logo_light' => 'Email Header (Light Only)'],
                ],
                'favicon' => [
                    'title' => 'Marketplace Favicon',
                    'desc' => 'Browser tab icon. Must be square (e.g. 32×32, 64×64, 128×128, 512×512 px).',
                    'slots' => ['favicon' => 'Square Favicon'],
                ],
            ];
        @endphp

        <div class="space-y-6">
            @foreach ($logoSections as $sectionKey => $section)
                <div class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
                    <div class="mb-4">
                        <h2 class="text-base font-bold text-zinc-900 dark:text-white">{{ $section['title'] }}</h2>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $section['desc'] }}</p>
                    </div>

                    <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                        @foreach ($section['slots'] as $slotKey => $slotLabel)
                            @php
                                $existingPath = $branding->logos[$slotKey] ?? ($slotKey === 'favicon' ? $branding->faviconPath : null);
                                $hasExisting = filled($existingPath);
                                $pendingUpload = $uploads[$slotKey] ?? null;

                                // What the site shows for this slot today: the upload, another upload it falls back
                                // to, or the built-in Khilauna logo (App\Branding\BuiltInBrand).
                                $fallbackUrl = null;
                                $fallbackLabel = '';
                                if (! $hasExisting) {
                                    $chainUrl = $slotKey === 'favicon' ? null : $branding->logoUrl($sectionKey, dark: str_ends_with($slotKey, '_dark'));
                                    $fallbackUrl = $chainUrl ?: \App\Branding\BuiltInBrand::forSlot($slotKey);
                                    $fallbackLabel = $chainUrl ? 'Uses another upload' : 'Built-in logo';
                                }
                                $previewUrl = $pendingUpload && $pendingUpload->isPreviewable() ? $pendingUpload->temporaryUrl() : ($hasExisting ? Storage::disk('public')->url($existingPath) : $fallbackUrl);
                            @endphp

                            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-800 bg-zinc-50/50 dark:bg-zinc-900/50 flex flex-col justify-between space-y-4">
                                <div>
                                    <div class="flex items-center justify-between mb-2">
                                        <span class="text-xs font-bold uppercase tracking-wider text-zinc-700 dark:text-zinc-300">{{ $slotLabel }}</span>
                                        @if ($hasExisting)
                                            <span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300">
                                                Custom File Set
                                            </span>
                                        @else
                                            <span class="inline-flex items-center rounded-full bg-zinc-100 px-2 py-0.5 text-[10px] font-semibold text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400">
                                                {{ $fallbackLabel }}
                                            </span>
                                        @endif
                                    </div>

                                    <!-- Live Preview Swatches (Light and Dark) -->
                                    <div class="grid grid-cols-2 gap-2 my-3">
                                        <!-- Light background preview -->
                                        <div class="flex flex-col items-center justify-center rounded-lg border border-zinc-200 bg-white p-3 h-20 text-center">
                                            @if ($previewUrl)
                                                <img src="{{ $previewUrl }}" alt="Current" class="max-h-12 max-w-full object-contain" />
                                            @else
                                                <span class="text-xs font-semibold text-zinc-400">No logo</span>
                                            @endif
                                            <span class="text-[9px] text-zinc-400 mt-1">Light BG</span>
                                        </div>

                                        <!-- Dark background preview -->
                                        <div class="flex flex-col items-center justify-center rounded-lg border border-zinc-700 bg-zinc-950 p-3 h-20 text-center">
                                            @if ($previewUrl)
                                                <img src="{{ $previewUrl }}" alt="Current" class="max-h-12 max-w-full object-contain" />
                                            @else
                                                <span class="text-xs font-semibold text-zinc-600">No logo</span>
                                            @endif
                                            <span class="text-[9px] text-zinc-500 mt-1">Dark BG</span>
                                        </div>
                                    </div>

                                    <!-- File input -->
                                    <div class="space-y-1">
                                        <input type="file"
                                               wire:model="uploads.{{ $slotKey }}"
                                               accept=".png,.jpg,.jpeg,.webp"
                                               class="block w-full text-xs text-zinc-500 file:mr-3 file:py-1 file:px-3 file:rounded-md file:border-0 file:text-xs file:font-semibold file:bg-zinc-200 file:text-zinc-800 hover:file:bg-zinc-300 dark:file:bg-zinc-700 dark:file:text-zinc-200 cursor-pointer" />
                                        <p class="text-[10px] text-zinc-400">
                                            PNG, JPG, WebP only (no SVG). Max 2 MB. Min 32px height.
                                            @if ($slotKey === 'favicon')
                                                Square, ideally 512×512. Ready-made files are in the project's <code>branding/icons</code> folder.
                                            @else
                                                Transparent PNG or WebP, about 540×250. Ready-made files are in the project's <code>branding/logo</code> folder.
                                            @endif
                                        </p>
                                        @error("uploads.{$slotKey}") <span class="text-xs text-red-600 block">{{ $message }}</span> @enderror
                                        @error($slotKey) <span class="text-xs text-red-600 block">{{ $message }}</span> @enderror
                                    </div>
                                </div>

                                <!-- Action Buttons -->
                                <div class="flex items-center justify-between pt-2 border-t border-zinc-200 dark:border-zinc-800">
                                    <div>
                                        @if ($hasExisting)
                                            <button type="button"
                                                    wire:click="resetLogo('{{ $slotKey }}')"
                                                    wire:confirm="Reset {{ $slotLabel }} to default? This will delete the custom uploaded file."
                                                    class="text-xs font-medium text-red-600 hover:text-red-700 dark:text-red-400 dark:hover:text-red-300 cursor-pointer">
                                                Reset to default
                                            </button>
                                        @endif
                                    </div>
                                    <div>
                                        @if ($pendingUpload)
                                            <button type="button"
                                                    wire:click="saveLogo('{{ $slotKey }}')"
                                                    class="inline-flex items-center gap-1 rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-semibold text-white shadow-xs hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200 transition cursor-pointer">
                                                Upload & Save
                                            </button>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <!-- Tab 3: Customer App Appearance -->
    @if ($activeTab === 'appearance')
        @php
            $themeService = app(AppThemeService::class);
            $presets = $themeService->presets();
            try {
                $previewPrimary = $themeService->normalizeHex($theme_primary);
                $previewAccent = $themeService->normalizeHex($theme_accent);
                $contrast = $themeService->checkContrast($previewPrimary, $previewAccent);
                $previewShades = $themeService->generateShades($previewPrimary);
            } catch (\InvalidArgumentException $e) {
                $previewPrimary = AppThemeService::DEFAULT_PRIMARY;
                $previewAccent = AppThemeService::DEFAULT_ACCENT;
                $contrast = [
                    'passes' => false,
                    'message' => $e->getMessage(),
                    'whiteOnPrimary500' => 0,
                    'whiteOnPrimary600' => 0,
                    'inkOnAccent' => 0,
                    'accentOnPrimary' => 0,
                    'accentOnHeader' => false,
                ];
                $previewShades = $themeService->generateShades($previewPrimary);
            }
            $customerLogoUrl = app(BrandingLookupInterface::class)->logoUrl('customer', true)
                ?? app(BrandingLookupInterface::class)->logoUrl('customer', false);
            $headerBackground = match ($theme_header_style) {
                'gradient' => "linear-gradient(135deg, {$previewShades['600']} 0%, {$previewShades['500']} 65%, {$previewShades['700']} 100%)",
                'pattern' => "radial-gradient(circle at 20% 20%, rgba(255,255,255,0.14) 0, rgba(255,255,255,0.14) 18px, transparent 19px), radial-gradient(circle at 85% 40%, rgba(255,255,255,0.10) 0, rgba(255,255,255,0.10) 24px, transparent 25px), {$previewShades['500']}",
                default => $previewShades['500'],
            };
        @endphp

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
            <!-- Controls -->
            <div class="lg:col-span-7 space-y-6 rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex items-center justify-between">
                    <div>
                        <h2 class="text-base font-bold text-zinc-900 dark:text-white">Customer App Theme</h2>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">
                            Changes go live on the customer app without a store release.
                        </p>
                    </div>
                    <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $theme_version ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300' : 'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300' }}">
                        {{ $theme_version ? "Published v{$theme_version}" : 'Default (brand.json)' }}
                    </span>
                </div>

                <!-- Presets -->
                <div>
                    <p class="text-xs font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-400 mb-2">Presets</p>
                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                        @foreach ($presets as $preset)
                            <button type="button"
                                    wire:click="applyPreset('{{ $preset['key'] }}')"
                                    class="flex items-center gap-2.5 rounded-xl border border-zinc-200 p-2.5 text-left hover:border-zinc-400 dark:border-zinc-700 dark:hover:border-zinc-500 transition cursor-pointer">
                                <span class="flex h-7 w-7 shrink-0 overflow-hidden rounded-lg border border-black/10">
                                    <span class="h-full w-1/2" style="background-color: {{ $preset['primary'] }}"></span>
                                    <span class="h-full w-1/2" style="background-color: {{ $preset['accent'] }}"></span>
                                </span>
                                <span class="min-w-0">
                                    <span class="block text-xs font-semibold text-zinc-900 dark:text-white truncate">{{ $preset['label'] }}</span>
                                    <span class="block text-[10px] text-zinc-500 capitalize">{{ $preset['headerStyle'] }}</span>
                                </span>
                            </button>
                        @endforeach
                    </div>
                </div>

                <!-- Colour Pickers -->
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label for="theme_primary" class="block text-xs font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-400">
                            Primary Colour
                        </label>
                        <div class="mt-2 flex items-center gap-2">
                            <input type="color"
                                   wire:model.live="theme_primary"
                                   aria-label="Primary colour picker"
                                   class="h-10 w-12 cursor-pointer rounded-lg border border-zinc-300 bg-transparent p-0.5 dark:border-zinc-700" />
                            <input type="text"
                                   id="theme_primary"
                                   wire:model.live="theme_primary"
                                   maxlength="7"
                                   class="block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 font-mono text-sm uppercase text-zinc-900 dark:border-zinc-700 dark:bg-zinc-950 dark:text-white" />
                        </div>
                        @error('theme_primary') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label for="theme_accent" class="block text-xs font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-400">
                            Accent Colour
                        </label>
                        <div class="mt-2 flex items-center gap-2">
                            <input type="color"
                                   wire:model.live="theme_accent"
                                   aria-label="Accent colour picker"
                                   class="h-10 w-12 cursor-pointer rounded-lg border border-zinc-300 bg-transparent p-0.5 dark:border-zinc-700" />
                            <input type="text"
                                   id="theme_accent"
                                   wire:model.live="theme_accent"
                                   maxlength="7"
                                   class="block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 font-mono text-sm uppercase text-zinc-900 dark:border-zinc-700 dark:bg-zinc-950 dark:text-white" />
                        </div>
                        @error('theme_accent') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                    </div>
                </div>

                <!-- Header Style -->
                <div>
                    <p class="text-xs font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-400 mb-2">Header Style</p>
                    <div class="grid grid-cols-3 gap-2">
                        @foreach (\App\Branding\Services\AppThemeService::HEADER_STYLES as $styleOption)
                            <label class="flex items-center justify-center gap-2 rounded-xl border px-3 py-2.5 text-xs font-semibold capitalize cursor-pointer transition {{ $theme_header_style === $styleOption ? 'border-zinc-900 bg-zinc-900 text-white dark:border-white dark:bg-white dark:text-zinc-900' : 'border-zinc-200 text-zinc-700 hover:border-zinc-400 dark:border-zinc-700 dark:text-zinc-300' }}">
                                <input type="radio" wire:model.live="theme_header_style" value="{{ $styleOption }}" class="sr-only" />
                                {{ $styleOption }}
                            </label>
                        @endforeach
                    </div>
                </div>

                <!-- Contrast Check -->
                <div class="rounded-xl border p-4 {{ $contrast['passes'] ? 'border-emerald-200 bg-emerald-50/70 dark:border-emerald-900 dark:bg-emerald-950/30' : 'border-red-200 bg-red-50 dark:border-red-900 dark:bg-red-950/30' }}">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-bold {{ $contrast['passes'] ? 'text-emerald-800 dark:text-emerald-300' : 'text-red-800 dark:text-red-300' }}">
                            {{ $contrast['passes'] ? 'WCAG AA Contrast Passed' : 'Low Contrast — Cannot Publish' }}
                        </span>
                        <span class="text-[11px] font-mono {{ $contrast['passes'] ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-red-400' }}">
                            Primary: {{ $contrast['whiteOnPrimary500'] }}:1 · Accent: {{ $contrast['inkOnAccent'] }}:1
                        </span>
                    </div>
                    @if ($contrast['passes'] && ! $contrast['accentOnHeader'])
                        <p class="mt-1 text-xs text-emerald-800 dark:text-emerald-300">The accent is faint on the header ({{ $contrast['accentOnPrimary'] }}:1), so the app shows the delivery time label in white there.</p>
                    @endif
                    @if (! $contrast['passes'])
                        <p class="mt-1 text-xs text-red-700 dark:text-red-300">{{ $contrast['message'] }}</p>
                    @endif
                </div>

                <!-- Actions -->
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 pt-4 dark:border-zinc-800">
                    <button type="button"
                            wire:click="resetTheme"
                            wire:confirm="Reset the customer app theme to default brand colours?"
                            class="rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800 cursor-pointer">
                        Reset to default
                    </button>
                    <button type="button"
                            wire:click="publishTheme"
                            @disabled(! $contrast['passes'])
                            class="rounded-lg bg-zinc-900 px-5 py-2 text-xs font-semibold text-white shadow-xs hover:bg-zinc-800 disabled:cursor-not-allowed disabled:opacity-40 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200 cursor-pointer">
                        Publish Theme
                    </button>
                </div>
            </div>

            <!-- Live Phone Mockup -->
            <div class="lg:col-span-5 flex flex-col items-center justify-start rounded-2xl border border-zinc-200 bg-zinc-50 p-6 dark:border-zinc-800 dark:bg-zinc-950">
                <p class="mb-3 text-xs font-bold uppercase tracking-wider text-zinc-500">Live Customer App Preview</p>
                <div class="w-[270px] overflow-hidden rounded-[28px] border-4 border-zinc-900 bg-[#F6F5F9] shadow-xl">
                    <!-- Header -->
                    <div class="px-3.5 pt-3.5 pb-3 text-white" style="background: {{ $headerBackground }}">
                        <div class="flex items-center justify-between gap-2">
                            <div class="min-w-0">
                                @if ($customerLogoUrl)
                                    <img src="{{ $customerLogoUrl }}" alt="Logo" class="h-5 max-w-[110px] object-contain" />
                                @else
                                    <span class="text-xs font-extrabold tracking-tight text-white">{{ $marketplace_name ?: brand_name() }}</span>
                                @endif
                                <div class="mt-0.5 flex items-center gap-1.5 text-[10px] text-white/90">
                                    <span class="rounded px-1.5 py-0.5 font-bold text-[#1A1523]" style="background-color: {{ $previewAccent }}">10 mins</span>
                                    <span class="truncate">Home · Sector 14</span>
                                </div>
                            </div>
                            <span class="flex h-7 w-7 items-center justify-center rounded-full bg-white/20 text-[11px] font-bold">U</span>
                        </div>
                        <div class="mt-2.5 flex items-center gap-2 rounded-xl bg-white px-3 py-2 text-[11px] text-zinc-400 shadow-xs">
                            <span>Search groceries &amp; snacks...</span>
                        </div>
                    </div>

                    <!-- Product Card -->
                    <div class="p-3 space-y-2.5">
                        <div class="flex items-center justify-between">
                            <span class="text-[11px] font-bold text-[#1A1523]">Fresh Picks</span>
                            <span class="text-[10px] font-semibold" style="color: {{ $previewPrimary }}">See all</span>
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            <div class="rounded-xl bg-white p-2 border border-zinc-200/70">
                                <div class="h-16 rounded-lg mb-2 flex items-center justify-center text-[10px] font-bold" style="background-color: {{ $previewShades['50'] }}; color: {{ $previewShades['700'] }}">
                                    Fresh Item
                                </div>
                                <div class="text-[11px] font-semibold text-[#1A1523] truncate">Farm Tomatoes</div>
                                <div class="text-[9px] text-zinc-500">500 g</div>
                                <div class="mt-1.5 flex items-center justify-between">
                                    <span class="text-[11px] font-bold text-[#1A1523]">₹29</span>
                                    <span class="rounded-md border px-2 py-0.5 text-[10px] font-extrabold" style="border-color: {{ $previewPrimary }}; color: {{ $previewPrimary }}; background-color: {{ $previewShades['50'] }}">ADD</span>
                                </div>
                            </div>
                            <div class="rounded-xl bg-white p-2 border border-zinc-200/70">
                                <div class="h-16 rounded-lg mb-2 flex items-center justify-center text-[10px] font-bold" style="background-color: {{ $previewShades['50'] }}; color: {{ $previewShades['700'] }}">
                                    Offer
                                </div>
                                <div class="text-[11px] font-semibold text-[#1A1523] truncate">Cold Brew</div>
                                <div class="text-[9px] text-zinc-500">250 ml</div>
                                <div class="mt-1.5 flex items-center justify-between">
                                    <span class="text-[11px] font-bold text-[#1A1523]">₹75</span>
                                    <span class="rounded-md px-2 py-0.5 text-[10px] font-extrabold text-white" style="background-color: {{ $previewPrimary }}">1 +</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Bottom Tabs -->
                    <div class="grid grid-cols-4 border-t border-zinc-200 bg-white px-2 py-2 text-center text-[9px] font-semibold">
                        <span style="color: {{ $previewPrimary }}">Home</span>
                        <span class="text-zinc-400">Categories</span>
                        <span class="text-zinc-400">Orders</span>
                        <span class="text-zinc-400">Account</span>
                    </div>
                </div>
            </div>
        </div>
        @php
            $displayTz = (string) config('app.display_timezone', 'Asia/Kolkata');
            $scheduled = $themeService->scheduledThemes();
            $runningSchedule = $themeService->currentScheduledTheme();
        @endphp
        <div class="mt-6 rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900" data-test="theme-schedule">
            <h3 class="text-sm font-bold text-zinc-900 dark:text-white">Schedule a theme</h3>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                Uses the colours and header style chosen above (same contrast check). Inside its dates the app shows it instead of the normal theme,
                then switches back on its own. Dates are in IST. Publishing or resetting the normal theme doesn't touch schedules.
            </p>
            @if ($runningSchedule)
                <p class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                    A scheduled theme is showing in the app now, until {{ $runningSchedule->ends_at?->setTimezone($displayTz)->format('d M Y, g:i A') }}.
                </p>
            @endif
            <div class="mt-4 grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                <div>
                    <label for="schedule_starts_at" class="block text-xs font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-400 mb-1.5">Starts</label>
                    <input id="schedule_starts_at" type="datetime-local" wire:model="schedule_starts_at" class="block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-950 dark:text-white" />
                </div>
                <div>
                    <label for="schedule_ends_at" class="block text-xs font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-400 mb-1.5">Ends</label>
                    <input id="schedule_ends_at" type="datetime-local" wire:model="schedule_ends_at" class="block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-950 dark:text-white" />
                </div>
                <button type="button" wire:click="scheduleTheme" @disabled(! $contrast['passes'])
                        class="rounded-lg bg-zinc-900 px-5 py-2 text-xs font-semibold text-white shadow-xs hover:bg-zinc-800 disabled:cursor-not-allowed disabled:opacity-40 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200 cursor-pointer">
                    Schedule this theme
                </button>
            </div>
            @error('schedule_starts_at') <span class="mt-2 block text-xs text-red-600">{{ $message }}</span> @enderror
            @error('schedule_ends_at') <span class="mt-2 block text-xs text-red-600">{{ $message }}</span> @enderror

            @if ($scheduled->isNotEmpty())
                <ul class="mt-5 divide-y divide-zinc-100 rounded-xl border border-zinc-200 text-sm dark:divide-zinc-800 dark:border-zinc-800">
                    @foreach ($scheduled as $item)
                        @php
                            $state = $item->ends_at && $item->ends_at->lessThanOrEqualTo(now()) ? 'Ended' : ($item->starts_at && $item->starts_at->lessThanOrEqualTo(now()) ? 'Showing now' : 'Upcoming');
                        @endphp
                        <li wire:key="schedule-{{ $item->id }}" class="flex flex-wrap items-center gap-3 px-3 py-2.5" data-test="schedule-row">
                            <span class="flex gap-1">
                                <span class="h-5 w-5 rounded-full border border-zinc-200" style="background-color: {{ $item->primary_hex }}"></span>
                                <span class="h-5 w-5 rounded-full border border-zinc-200" style="background-color: {{ $item->accent_hex }}"></span>
                            </span>
                            <span class="min-w-0 flex-1 text-zinc-700 dark:text-zinc-300">
                                {{ $item->starts_at?->setTimezone($displayTz)->format('d M Y, g:i A') }} → {{ $item->ends_at?->setTimezone($displayTz)->format('d M Y, g:i A') }}
                                <span class="text-xs capitalize text-zinc-500">· {{ $item->header_style }}</span>
                            </span>
                            <span class="rounded-md px-2 py-0.5 text-xs font-semibold {{ $state === 'Showing now' ? 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200' : ($state === 'Upcoming' ? 'bg-sky-100 text-sky-900 dark:bg-sky-950 dark:text-sky-200' : 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300') }}">{{ $state }}</span>
                            <button type="button" wire:click="deleteSchedule({{ $item->id }})" wire:confirm="Delete this scheduled theme?" class="text-xs font-semibold text-red-700 hover:underline dark:text-red-400 cursor-pointer">Delete</button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif
</div>

