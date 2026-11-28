<?php

use App\Marketing\BrevoClient;
use App\Marketing\Jobs\SyncMarketingContact;
use App\Marketing\Models\MarketingConsent;
use App\Marketing\Models\MarketingContact;
use App\Marketing\Models\MarketingSetting;
use App\Marketing\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Admin → Email marketing (docs/prompts/brevo.md): the Brevo connection, the lists contacts go to, who agreed to offers
 * by email, and sync errors.
 */
new #[Layout('layouts.admin')] #[Title('Email marketing')] class extends Component {
    public bool $enabled = false;
    public ?int $customersListId = null;
    public ?int $newsletterListId = null;

    /** @var array{company: string, email: string, plan: string}|null */
    public ?array $account = null;
    /** @var list<array{id: int, name: string, subscribers: int}> */
    public array $lists = [];
    public ?string $connectionError = null;

    public function mount(): void
    {
        $setting = MarketingSetting::query()->firstOrNew();
        $this->enabled = (bool) $setting->enabled;
        $this->customersListId = $setting->customers_list_id;
        $this->newsletterListId = $setting->newsletter_list_id;
    }

    #[Computed]
    public function canManage(): bool
    {
        return (bool) Auth::guard('admin')->user()?->can(AdminPermissions::MARKETING_MANAGE);
    }

    #[Computed]
    public function keySet(): bool
    {
        return app(BrevoClient::class)->configured();
    }

    #[Computed]
    public function webhookUrl(): ?string
    {
        $secret = (string) config('services.brevo.webhook_secret');

        return $secret !== '' ? route('webhooks.brevo', $secret) : null;
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function stats(): array
    {
        return [
            'customers' => User::where('marketing_email', true)->whereNotNull('email')->count(),
            'subscribers' => NewsletterSubscriber::where('status', NewsletterSubscriber::SUBSCRIBED)->count(),
            'pending_confirm' => NewsletterSubscriber::where('status', NewsletterSubscriber::PENDING)->count(),
            'synced' => MarketingContact::where('status', MarketingContact::SYNCED)->count(),
            'waiting' => MarketingContact::where('status', MarketingContact::PENDING)->count(),
            'failed' => MarketingContact::where('status', MarketingContact::FAILED)->count(),
            'unsubscribed' => MarketingContact::where('status', MarketingContact::UNSUBSCRIBED)->count(),
        ];
    }

    #[Computed]
    public function failures()
    {
        return MarketingContact::where('status', MarketingContact::FAILED)->latest('updated_at')->limit(10)->get();
    }

    #[Computed]
    public function recentConsents()
    {
        return MarketingConsent::latest('id')->limit(15)->get();
    }

    public function testConnection(BrevoClient $brevo): void
    {
        $this->authorize(AdminPermissions::MARKETING_VIEW);
        $this->connectionError = null;
        try {
            $this->account = $brevo->account();
            $this->lists = $brevo->lists();
        } catch (\Throwable $e) {
            $this->account = null;
            $this->connectionError = $e->getMessage();
        }
    }

    /** Creates the contact fields and the two lists in Brevo when missing. */
    public function prepareBrevo(BrevoClient $brevo): void
    {
        $this->authorize(AdminPermissions::MARKETING_MANAGE);
        try {
            $created = $brevo->ensureAttributes();
            $lists = collect($brevo->lists());
            $this->customersListId ??= $lists->firstWhere('name', 'Khilauna customers')['id'] ?? $brevo->createList('Khilauna customers');
            $this->newsletterListId ??= $lists->firstWhere('name', 'Khilauna newsletter')['id'] ?? $brevo->createList('Khilauna newsletter');
            $this->lists = $brevo->lists();
            $this->connectionError = null;
        } catch (\Throwable $e) {
            $this->connectionError = $e->getMessage();

            return;
        }

        session()->flash('status', 'Brevo is ready'.($created ? ' (added fields: '.implode(', ', $created).')' : '').'. Check the lists below and save.');
    }

    public function save(): void
    {
        $this->authorize(AdminPermissions::MARKETING_MANAGE);
        $this->validate([
            'customersListId' => ['nullable', 'integer', 'min:1', 'required_if:enabled,true'],
            'newsletterListId' => ['nullable', 'integer', 'min:1', 'required_if:enabled,true', 'different:customersListId'],
        ], [
            'customersListId.required_if' => 'Choose the customers list before switching on.',
            'newsletterListId.required_if' => 'Choose the newsletter list before switching on.',
            'newsletterListId.different' => 'Use a different list for newsletter sign-ups.',
        ]);

        if ($this->enabled && ! $this->keySet) {
            $this->addError('enabled', 'Add BREVO_API_KEY to the server first.');

            return;
        }

        $setting = MarketingSetting::query()->firstOrNew();
        $wasEnabled = (bool) $setting->enabled;
        $setting->fill([
            'enabled' => $this->enabled,
            'customers_list_id' => $this->customersListId,
            'newsletter_list_id' => $this->newsletterListId,
        ])->save();

        AdminActivityLogger::log('marketing.settings_updated', $setting, ['enabled' => $this->enabled]);

        $queued = (! $wasEnabled && $this->enabled) ? $this->queuePending() : 0;
        session()->flash('status', 'Saved.'.($queued ? " {$queued} contacts are being sent to Brevo." : ''));
    }

    public function syncPending(): void
    {
        $this->authorize(AdminPermissions::MARKETING_MANAGE);
        if (! MarketingSetting::current()->isActive()) {
            session()->flash('status', 'Switch the sync on (with both lists) first.');

            return;
        }
        $queued = $this->queuePending();
        session()->flash('status', $queued ? "{$queued} contacts are being sent to Brevo." : 'Nothing is waiting.');
    }

    /** Everyone who agreed but isn't in Brevo yet, plus waiting and failed contacts. */
    private function queuePending(): int
    {
        $emails = MarketingContact::whereIn('status', [MarketingContact::PENDING, MarketingContact::FAILED])->pluck('email');
        $known = MarketingContact::pluck('email')->all();
        $emails = $emails
            ->merge(User::where('marketing_email', true)->whereNotNull('email')->pluck('email')->map(fn ($e) => mb_strtolower($e))->diff($known))
            ->merge(NewsletterSubscriber::where('status', NewsletterSubscriber::SUBSCRIBED)->pluck('email')->diff($known))
            ->unique()->values();

        foreach ($emails as $email) {
            MarketingContact::firstOrCreate(['email' => $email], ['status' => MarketingContact::PENDING]);
            SyncMarketingContact::dispatch($email);
        }

        return $emails->count();
    }
}; ?>

<div class="space-y-6">
    <div>
        <h1 class="text-xl font-bold tracking-tight text-zinc-900 dark:text-white sm:text-2xl">Email marketing</h1>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Offers by email through Brevo, only to people who agreed. Order emails are separate and always sent.</p>
    </div>

    @if (session('status'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-xs font-semibold text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/50 dark:text-emerald-300" data-test="marketing-status">{{ session('status') }}</div>
    @endif
    @if ($connectionError)
        <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-xs font-semibold text-red-800 dark:border-red-900/50 dark:bg-red-950/50 dark:text-red-300" data-test="marketing-error">{{ $connectionError }}</div>
    @endif

    {{-- Counts --}}
    <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
        @foreach ([
            'customers' => 'Customers who agreed',
            'subscribers' => 'Newsletter sign-ups',
            'pending_confirm' => 'Waiting to confirm',
            'synced' => 'In Brevo',
            'waiting' => 'Waiting to send',
            'failed' => 'Failed',
            'unsubscribed' => 'Unsubscribed',
        ] as $key => $label)
            <div class="rounded-2xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900" data-test="stat-{{ $key }}">
                <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ $label }}</div>
                <div class="mt-1 text-2xl font-black {{ $key === 'failed' && $this->stats[$key] > 0 ? 'text-red-600' : 'text-zinc-900 dark:text-white' }}">{{ number_format($this->stats[$key]) }}</div>
            </div>
        @endforeach
    </div>

    {{-- Connection --}}
    <div class="rounded-2xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900 space-y-4">
        <h2 class="text-base font-bold text-zinc-900 dark:text-white">Brevo connection</h2>
        <p class="text-sm {{ $this->keySet ? 'text-emerald-700 dark:text-emerald-400' : 'text-amber-700 dark:text-amber-400' }}" data-test="key-status">
            {{ $this->keySet ? 'API key is set on the server.' : 'No API key yet: add BREVO_API_KEY to the server\'s .env.' }}
        </p>
        @if ($account)
            <p class="text-sm text-zinc-700 dark:text-zinc-300" data-test="account-info">Connected to <strong>{{ $account['company'] ?: $account['email'] }}</strong>{{ $account['plan'] ? ' · plan: '.$account['plan'] : '' }}</p>
        @endif
        <div class="flex flex-wrap gap-2">
            <button type="button" wire:click="testConnection" @disabled(! $this->keySet) class="rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 disabled:opacity-50 dark:border-zinc-700 dark:text-zinc-200">Test connection</button>
            @if ($this->canManage)
                <button type="button" wire:click="prepareBrevo" @disabled(! $this->keySet) class="rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 disabled:opacity-50 dark:border-zinc-700 dark:text-zinc-200" data-test="prepare-brevo">Prepare Brevo (fields and lists)</button>
            @endif
        </div>

        @if ($lists)
            <ul class="text-xs text-zinc-600 dark:text-zinc-300">
                @foreach ($lists as $list)
                    <li>#{{ $list['id'] }} · {{ $list['name'] }} · {{ number_format($list['subscribers']) }} contacts</li>
                @endforeach
            </ul>
        @endif

        @if ($this->canManage)
            <form wire:submit="save" class="space-y-4 border-t border-zinc-100 pt-4 dark:border-zinc-800">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="customers-list" class="text-xs font-bold text-zinc-800 dark:text-zinc-200">Customers list ID</label>
                        <input id="customers-list" type="number" min="1" wire:model="customersListId" class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('customersListId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="newsletter-list" class="text-xs font-bold text-zinc-800 dark:text-zinc-200">Newsletter list ID</label>
                        <input id="newsletter-list" type="number" min="1" wire:model="newsletterListId" class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('newsletterListId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>
                <label class="flex items-center gap-2 text-sm font-semibold text-zinc-800 dark:text-zinc-200">
                    <input type="checkbox" wire:model="enabled" class="size-4 rounded border-zinc-300" data-test="marketing-enabled" />
                    Send people who agreed to Brevo
                </label>
                @error('enabled') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                <div class="flex flex-wrap gap-2">
                    <button type="submit" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-bold text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900" data-test="marketing-save">Save</button>
                    <button type="button" wire:click="syncPending" class="rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200">Send waiting contacts now</button>
                </div>
            </form>

            <div class="border-t border-zinc-100 pt-4 text-xs text-zinc-600 dark:border-zinc-800 dark:text-zinc-300">
                <p class="font-bold text-zinc-800 dark:text-zinc-200">Unsubscribe webhook</p>
                @if ($this->webhookUrl)
                    <p class="mt-1">In Brevo → Settings → Webhooks, add a <strong>marketing</strong> webhook for <em>Unsubscribed</em> and <em>Marked as spam</em> with this address:</p>
                    <code class="mt-1 block break-all rounded bg-zinc-100 p-2 dark:bg-zinc-800" data-test="webhook-url">{{ $this->webhookUrl }}</code>
                @else
                    <p class="mt-1">Add BREVO_WEBHOOK_SECRET (a long random text) to the server's .env, then the address to give Brevo shows here.</p>
                @endif
            </div>
        @endif
    </div>

    @if ($this->failures->isNotEmpty())
        <div class="rounded-2xl border border-red-200 bg-white p-6 dark:border-red-900/50 dark:bg-zinc-900">
            <h2 class="text-base font-bold text-zinc-900 dark:text-white">Recent sync errors</h2>
            <ul class="mt-3 divide-y divide-zinc-100 text-xs dark:divide-zinc-800">
                @foreach ($this->failures as $failure)
                    <li class="py-2 text-zinc-600 dark:text-zinc-300"><strong>{{ $failure->email }}</strong> · {{ $failure->attempts }} tries · {{ $failure->last_error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="rounded-2xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <h2 class="text-base font-bold text-zinc-900 dark:text-white">Latest consent answers</h2>
        @if ($this->recentConsents->isEmpty())
            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">Nobody has answered yet.</p>
        @else
            <ul class="mt-3 divide-y divide-zinc-100 text-xs dark:divide-zinc-800" data-test="consent-log">
                @foreach ($this->recentConsents as $consent)
                    <li class="flex flex-wrap justify-between gap-2 py-2 text-zinc-600 dark:text-zinc-300">
                        <span><strong>{{ $consent->email }}</strong> · {{ ['opt_in' => 'Agreed', 'opt_out' => 'Withdrew', 'pending' => 'Asked to confirm', 'confirm' => 'Confirmed by email'][$consent->action] ?? $consent->action }} · {{ ucfirst($consent->source) }}</span>
                        <span>@datetime($consent->created_at)</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</div>
