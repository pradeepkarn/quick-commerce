<?php

use App\Insights\InsightsEraser;
use App\Insights\Models\InsightConsent;
use App\Insights\Models\InsightEvent;
use App\Insights\Models\InsightSetting;
use App\Insights\Models\InsightVisitor;
use App\Models\User;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Admin → Insights (docs/prompts/visitor-insights.md): switch visitor tracking on or off, how long it is kept, the
 * team's own addresses, the cookie banner text; and deleting a person's data on request.
 */
new #[Layout('layouts.admin')] #[Title('Visitor Insights')] class extends Component {
    public bool $trackingEnabled = false;
    public bool $recommendationsEnabled = true;
    public int $retentionDays = 180;
    public string $excludedIps = '';
    public string $bannerText = '';
    // Meta Pixel for Instagram and Facebook ads (App\Insights\MetaPixel); empty = off
    public string $metaPixelId = '';

    // Delete data
    public string $eraseLookup = '';
    /** @var array{kind: string, key: string, label: string, events: int, visitors: int}|null */
    #[Locked]
    public ?array $eraseTarget = null;
    public bool $eraseSearched = false;

    public function mount(): void
    {
        $setting = InsightSetting::query()->firstOrNew();
        $this->trackingEnabled = (bool) $setting->tracking_enabled;
        $this->recommendationsEnabled = $setting->exists ? (bool) $setting->recommendations_enabled : true;
        $this->retentionDays = (int) ($setting->retention_days ?? 180);
        $this->excludedIps = (string) $setting->excluded_ips;
        $this->bannerText = $setting->bannerText();
        $this->metaPixelId = (string) $setting->meta_pixel_id;
    }

    #[Computed]
    public function canManage(): bool
    {
        return (bool) Auth::guard('admin')->user()?->can(AdminPermissions::INSIGHTS_MANAGE);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function stats(): array
    {
        return [
            'visitors' => InsightVisitor::where('consent_choice', 'all')->count(),
            'linked' => InsightVisitor::where('consent_choice', 'all')->whereNotNull('user_id')->count(),
            'events_week' => InsightEvent::where('created_at', '>=', now()->subDays(7))->count(),
            'allowed' => InsightConsent::where('choice', 'all')->where('created_at', '>=', now()->subDays(30))->count(),
            'essential' => InsightConsent::where('choice', 'essential')->where('created_at', '>=', now()->subDays(30))->count(),
        ];
    }

    public function save(): void
    {
        $this->authorize(AdminPermissions::INSIGHTS_MANAGE);

        $this->validate([
            'retentionDays' => ['required', 'integer', 'min:30', 'max:730'],
            'excludedIps' => ['nullable', 'string', 'max:2000'],
            'bannerText' => ['required', 'string', 'min:40', 'max:1000'],
            'metaPixelId' => ['nullable', 'regex:/^\d{6,20}$/'],
        ], [
            'metaPixelId.regex' => 'A Pixel ID is the number from Meta Events Manager, digits only.',
        ]);

        $pixelId = trim($this->metaPixelId);
        $text = trim($this->bannerText);
        // The standard wording follows the Pixel: it names Meta while the Pixel is on
        if ($pixelId !== '' && $text === InsightSetting::DEFAULT_BANNER) {
            $text = InsightSetting::DEFAULT_BANNER_ADS;
        } elseif ($pixelId === '' && $text === InsightSetting::DEFAULT_BANNER_ADS) {
            $text = InsightSetting::DEFAULT_BANNER;
        }
        // Own wording that promises nothing goes to advertisers cannot be used with the Pixel
        if ($pixelId !== '' && preg_match('/nothing is shared with advertisers/i', $text)) {
            $this->addError('bannerText', 'The banner says nothing is shared with advertisers. With the Meta Pixel on, say that Meta measures visits from your ads.');

            return;
        }

        $ips = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $this->excludedIps) ?: []))));
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                $this->addError('excludedIps', "\"{$ip}\" is not an IP address.");

                return;
            }
        }

        $setting = InsightSetting::query()->firstOrNew();
        $pixelChanged = $setting->exists && trim((string) $setting->meta_pixel_id) !== $pixelId;
        // New wording, or the Pixel turned on or off: everyone is asked again
        $textChanged = $setting->exists && ($setting->bannerText() !== $text || $pixelChanged);

        $setting->fill([
            'tracking_enabled' => $this->trackingEnabled,
            'recommendations_enabled' => $this->recommendationsEnabled,
            'retention_days' => $this->retentionDays,
            'excluded_ips' => $ips === [] ? null : implode("\n", $ips),
            'banner_text' => in_array($text, [InsightSetting::DEFAULT_BANNER, InsightSetting::DEFAULT_BANNER_ADS], true) ? null : $text,
            'meta_pixel_id' => $pixelId === '' ? null : $pixelId,
        ]);
        if ($textChanged) {
            $setting->banner_version = (int) ($setting->banner_version ?? 1) + 1;
        }
        $setting->save();
        $this->excludedIps = (string) $setting->excluded_ips;
        $this->bannerText = $setting->bannerText();

        AdminActivityLogger::log('insights.settings_updated', $setting, [
            'tracking_enabled' => $this->trackingEnabled,
            'retention_days' => $this->retentionDays,
            'banner_version' => $setting->banner_version,
            'meta_pixel' => $pixelId !== '',
        ]);

        session()->flash('status', 'Saved.'.($textChanged ? ' The banner text changed, so visitors are asked again.' : ''));
    }

    public function addMyIp(): void
    {
        $this->authorize(AdminPermissions::INSIGHTS_MANAGE);
        $ip = (string) request()->ip();
        if (! in_array($ip, preg_split('/[\s,]+/', $this->excludedIps) ?: [], true)) {
            $this->excludedIps = trim($this->excludedIps."\n".$ip);
        }
    }

    public function findForErase(): void
    {
        $this->authorize(AdminPermissions::INSIGHTS_MANAGE);
        $this->validate(['eraseLookup' => ['required', 'string', 'max:200']]);
        $this->eraseSearched = true;
        $this->eraseTarget = null;
        $lookup = trim($this->eraseLookup);

        if (Str::isUlid(strtoupper($lookup))) {
            $id = strtoupper($lookup);
            $events = InsightEvent::where('visitor_id', $id)->count();
            $visitors = InsightVisitor::whereKey($id)->count();
            if ($events + $visitors > 0) {
                $this->eraseTarget = ['kind' => 'visitor', 'key' => $id, 'label' => 'Visitor '.$id, 'events' => $events, 'visitors' => $visitors];
            }

            return;
        }

        $digits = preg_replace('/\D/', '', $lookup) ?? '';
        $user = str_contains($lookup, '@')
            ? User::where('email', $lookup)->first()
            : (strlen($digits) >= 10 ? User::where('phone', 'like', '%'.substr($digits, -10))->first() : null);
        if ($user === null) {
            return;
        }

        $visitorIds = InsightVisitor::where('user_id', $user->id)->pluck('id')->all();
        $this->eraseTarget = [
            'kind' => 'user',
            'key' => (string) $user->id,
            'label' => $user->name.' ('.($user->email ?? $user->phone).')',
            'events' => InsightEvent::where('user_id', $user->id)->orWhereIn('visitor_id', $visitorIds)->count(),
            'visitors' => count($visitorIds),
        ];
    }

    public function erase(InsightsEraser $eraser): void
    {
        $this->authorize(AdminPermissions::INSIGHTS_MANAGE);
        if ($this->eraseTarget === null) {
            return;
        }

        $target = $this->eraseTarget;
        $result = $target['kind'] === 'user' ? $eraser->eraseUser((int) $target['key']) : $eraser->eraseVisitor($target['key']);

        AdminActivityLogger::log('insights.data_erased', null, ['kind' => $target['kind'], 'key' => $target['key']] + $result);

        $this->eraseTarget = null;
        $this->eraseSearched = false;
        $this->eraseLookup = '';
        session()->flash('status', "Deleted {$result['events']} events, {$result['visitors']} visitors and {$result['consents']} consent records for {$target['label']}.");
    }
}; ?>

@php
    $inputClass = 'mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white';
    $stats = $this->stats;
@endphp

<div class="space-y-6">
    <div class="border-b border-zinc-200 pb-5 dark:border-zinc-800">
        <a href="{{ route('admin.insights.dashboard') }}" wire:navigate class="text-xs font-medium text-zinc-500 hover:text-zinc-900 dark:hover:text-white">← Insights</a>
        <h1 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Insights settings</h1>
        <p class="text-sm text-zinc-500 dark:text-zinc-400">
            What shoppers look at, search for and add to their cart, kept in our own database, only for visitors who allow it on the
            cookie banner. Signed-in customers are linked to their history. Used later for recommendations and offers.
        </p>
    </div>

    @if (session('status'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-300" data-test="insights-status">
            {{ session('status') }}
        </div>
    @endif

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-5" data-test="insights-stats">
        @foreach ([
            ['Visitors tracked', $stats['visitors']],
            ['Linked to a customer', $stats['linked']],
            ['Events, last 7 days', $stats['events_week']],
            ['Allowed, last 30 days', $stats['allowed']],
            ['Essential only, 30 days', $stats['essential']],
        ] as [$label, $value])
            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $label }}</p>
                <p class="mt-1 text-xl font-bold text-zinc-900 dark:text-white">{{ number_format($value) }}</p>
            </div>
        @endforeach
    </div>

    <form wire:submit="save" class="space-y-5 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900" data-test="insights-settings-form">
        <h2 class="text-base font-semibold text-zinc-900 dark:text-white">Settings</h2>

        <label class="flex items-start gap-3">
            <input wire:model="trackingEnabled" type="checkbox" class="mt-0.5 rounded border-zinc-300" @disabled(! $this->canManage) data-test="insights-enabled" />
            <span>
                <span class="block text-sm font-medium text-zinc-900 dark:text-white">Record visitor behaviour</span>
                <span class="block text-xs text-zinc-500 dark:text-zinc-400">
                    Shows the cookie banner on the shop. Nothing is recorded until a visitor taps "Allow personalisation".
                    Before switching on, add a line to the Privacy Policy about what is recorded and why.
                </span>
            </span>
        </label>

        <label class="flex items-start gap-3">
            <input wire:model="recommendationsEnabled" type="checkbox" class="mt-0.5 rounded border-zinc-300" @disabled(! $this->canManage) data-test="insights-recommendations" />
            <span>
                <span class="block text-sm font-medium text-zinc-900 dark:text-white">Show product recommendations</span>
                <span class="block text-xs text-zinc-500 dark:text-zinc-400">
                    "Recently viewed" and "Picked for you" on the home page (only for visitors who allowed it), "Popular right now",
                    "Customers also viewed" on product pages and "You may also like" in the cart.
                </span>
            </span>
        </label>

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="i-retention" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Keep data for (days)</label>
                <input wire:model="retentionDays" id="i-retention" type="number" min="30" max="730" class="{{ $inputClass }}" @disabled(! $this->canManage) />
                <p class="mt-1 text-[11px] text-zinc-500">Older activity is deleted every night. 30 to 730 days.</p>
                @error('retentionDays') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="i-ips" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Do not record these IP addresses</label>
                <textarea wire:model="excludedIps" id="i-ips" rows="3" placeholder="One per line: the team's own" class="{{ $inputClass }}" @disabled(! $this->canManage)></textarea>
                @if ($this->canManage)
                    <button type="button" wire:click="addMyIp" class="mt-1 text-xs font-medium text-zinc-600 underline hover:text-zinc-900 dark:text-zinc-400">Add my address ({{ request()->ip() }})</button>
                @endif
                @error('excludedIps') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>
        </div>

        <div>
            <label for="i-banner" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Cookie banner text</label>
            <textarea wire:model="bannerText" id="i-banner" rows="4" class="{{ $inputClass }}" @disabled(! $this->canManage)></textarea>
            <p class="mt-1 text-[11px] text-zinc-500">Changing the wording asks every visitor again. Admin staff are never recorded.</p>
            @error('bannerText') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        <div>
            <label for="i-pixel" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Meta Pixel ID (Instagram and Facebook ads)</label>
            <input wire:model="metaPixelId" id="i-pixel" inputmode="numeric" placeholder="e.g. 1234567890123456" data-test="insights-pixel" class="{{ $inputClass }} sm:max-w-xs" @disabled(! $this->canManage) />
            <p class="mt-1 text-[11px] text-zinc-500">
                From Meta Events Manager. Leave empty to keep it off. It runs only for visitors who tap "Allow" and sends
                product views, add to cart, checkout and orders, so your ads can be measured. Turning it on or off asks every visitor again,
                and the standard banner wording then mentions Meta.
            </p>
            @error('metaPixelId') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        @if ($this->canManage)
            <button type="submit" data-test="insights-save" class="rounded-lg bg-zinc-900 px-4 py-2 text-sm font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900">Save settings</button>
        @endif
    </form>

    @if ($this->canManage)
        <div class="space-y-3 rounded-xl border border-red-200 bg-white p-5 dark:border-red-900/50 dark:bg-zinc-900" data-test="insights-erase">
            <h2 class="text-base font-semibold text-zinc-900 dark:text-white">Delete a person's data</h2>
            <p class="text-xs text-zinc-500 dark:text-zinc-400">
                When a customer asks, delete everything recorded about them: their activity, the browsers linked to them and their
                cookie choices. Their account and orders are not touched.
            </p>
            <form wire:submit="findForErase" class="flex flex-wrap items-end gap-3">
                <div class="min-w-64 flex-1">
                    <label for="i-erase" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Email, mobile number or visitor ID</label>
                    <input wire:model="eraseLookup" id="i-erase" type="text" class="{{ $inputClass }}" />
                    @error('eraseLookup') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <button type="submit" data-test="insights-erase-find" class="rounded-lg border border-zinc-300 px-4 py-2 text-sm font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">Find</button>
            </form>
            @if ($eraseSearched)
                @if ($eraseTarget === null)
                    <p class="text-sm text-zinc-600 dark:text-zinc-400" data-test="insights-erase-none">Nothing recorded for that.</p>
                @else
                    <div class="flex flex-wrap items-center gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-900 dark:bg-red-950/30 dark:text-red-200" data-test="insights-erase-found">
                        <span><strong>{{ $eraseTarget['label'] }}</strong>: {{ number_format($eraseTarget['events']) }} events on {{ $eraseTarget['visitors'] }} browser(s).</span>
                        <button type="button" wire:click="erase" wire:confirm="Delete all of this for good? It cannot be undone." data-test="insights-erase-confirm"
                                class="ml-auto rounded-lg bg-red-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-red-700">Delete for good</button>
                    </div>
                @endif
            @endif
        </div>
    @endif
</div>
