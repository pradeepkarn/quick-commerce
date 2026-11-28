<?php

use App\Alerts\Models\OrderAlertSetting;
use App\Alerts\OrderAlerts;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use App\Support\MailTester;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The live mail settings (from the server's .env; password hidden) and a test email, sent right away.
 */
new #[Layout('layouts.admin')] #[Title('Email Settings')] class extends Component {
    public string $testTo = '';

    public ?string $result = null;

    public bool $sent = false;

    /** Order alerts (docs/prompts/order-alerts.md, R3): addresses as typed, and the kinds switched on */
    public string $alertRecipients = '';

    /** @var list<string> */
    public array $alertKinds = [];

    public function mount(): void
    {
        $this->authorize(AdminPermissions::BRANDING_VIEW);
        $this->testTo = (string) (auth('admin')->user()->email ?? '');

        $alerts = OrderAlertSetting::current();
        $this->alertRecipients = implode(', ', $alerts->recipientList());
        $this->alertKinds = $alerts->kinds === null ? array_keys(OrderAlerts::KINDS) : array_values((array) $alerts->kinds);
    }

    public function saveAlerts(): void
    {
        $this->authorize(AdminPermissions::BRANDING_MANAGE);

        try {
            $recipients = OrderAlerts::parseRecipients($this->alertRecipients);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->addError('alertRecipients', collect($e->errors())->flatten()->first() ?? 'Check the addresses.');

            return;
        }
        $kinds = array_values(array_intersect(array_keys(OrderAlerts::KINDS), $this->alertKinds));

        $setting = OrderAlertSetting::query()->first() ?? new OrderAlertSetting;
        $setting->fill(['recipients' => $recipients, 'kinds' => $kinds])->save();

        $this->alertRecipients = implode(', ', $recipients);
        AdminActivityLogger::log('settings.order_alerts', null, ['recipients' => count($recipients), 'kinds' => $kinds]);
        session()->flash('alerts_saved', $recipients === [] ? 'Saved. No address is set, so no order alerts are sent.' : 'Saved. Order alerts go to '.implode(', ', $recipients).'.');
    }

    public function sendTest(MailTester $tester): void
    {
        $this->authorize(AdminPermissions::BRANDING_MANAGE);
        $this->validate(['testTo' => ['required', 'email']]);

        try {
            $tester->send($this->testTo);
            $this->sent = $tester->delivers();
            $this->result = $tester->resultFor($this->testTo);
        } catch (\Throwable $e) {
            $this->sent = false;
            $this->result = 'Not sent: '.$e->getMessage();
        }

        AdminActivityLogger::log('settings.mail_test', null, ['to' => $this->testTo, 'sent' => $this->sent]);
    }
}; ?>

<div class="space-y-6">
    <div>
        <h1 class="text-xl font-extrabold text-zinc-900 dark:text-white">Email</h1>
        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
            Outgoing email (orders, password resets, seller notices) uses the MAIL_* settings in the server's <code>.env</code>.
            After changing them, run <code>php artisan optimize</code> on the server.
        </p>
    </div>

    <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
        <div class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-3">
            <h3 class="text-xs font-bold uppercase tracking-wider text-zinc-400 border-b border-zinc-100 pb-3 dark:border-zinc-800">Settings in use</h3>
            <dl class="grid grid-cols-3 gap-y-2 text-xs" data-test="mail-settings">
                @foreach (app(\App\Support\MailTester::class)->summary() as $label => $value)
                    <dt class="text-zinc-500">{{ $label }}</dt>
                    <dd class="col-span-2 font-mono text-zinc-900 dark:text-white break-all">{{ $value }}</dd>
                @endforeach
            </dl>
            @if (in_array(config('mail.default'), ['log', 'array'], true))
                <p class="rounded-lg bg-amber-50 p-2 text-xs font-semibold text-amber-800 dark:bg-amber-950/40 dark:text-amber-300">
                    Mailer "{{ config('mail.default') }}" does not send real email; it only writes it to the log.
                </p>
            @endif
        </div>

        <div class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-3">
            <h3 class="text-xs font-bold uppercase tracking-wider text-zinc-400 border-b border-zinc-100 pb-3 dark:border-zinc-800">Send a test email</h3>
            @can('branding.manage')
                <div class="flex flex-wrap items-start gap-2">
                    <div>
                        <input type="email" wire:model="testTo" data-test="mail-test-to" class="w-64 rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-900 dark:text-white" />
                        @error('testTo') <p class="mt-1 text-xs text-red-500">{{ $message }}</p> @enderror
                    </div>
                    <button type="button" wire:click="sendTest" wire:loading.attr="disabled" data-test="mail-test-send" class="rounded-lg bg-zinc-900 px-4 py-1.5 text-xs font-bold uppercase tracking-wider text-white hover:bg-zinc-800 dark:bg-zinc-100 dark:text-zinc-900">
                        <span wire:loading.remove wire:target="sendTest">Send test email</span>
                        <span wire:loading wire:target="sendTest">Sending…</span>
                    </button>
                </div>
                @if ($result)
                    <p data-test="mail-test-result" class="rounded-lg p-3 text-xs font-semibold break-all {{ $sent ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300' : 'bg-red-50 text-red-800 dark:bg-red-950/40 dark:text-red-300' }}">{{ $result }}</p>
                @endif
            @else
                <p class="text-xs text-zinc-500">Sending a test needs the Branding: manage permission.</p>
            @endcan
            <p class="text-[11px] text-zinc-500">From the server: <code>php artisan mail:test you@example.com</code></p>
        </div>
    </div>

    {{-- The owner's order alerts (docs/prompts/order-alerts.md, R3) --}}
    <div class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-4" data-test="order-alerts">
        <div class="border-b border-zinc-100 pb-3 dark:border-zinc-800">
            <h3 class="text-xs font-bold uppercase tracking-wider text-zinc-400">Order alerts</h3>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">An email to you for each order event below, with a link to the order in admin. Customers and sellers get their own emails as before.</p>
        </div>

        @if (session('alerts_saved'))
            <p class="rounded-lg bg-emerald-50 p-2 text-xs font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300" data-test="order-alerts-saved">{{ session('alerts_saved') }}</p>
        @endif

        <div>
            <label for="alert-recipients" class="text-xs font-bold text-zinc-800 dark:text-zinc-200">Send alerts to (up to {{ \App\Alerts\OrderAlerts::MAX_RECIPIENTS }} addresses, separated by commas)</label>
            <input id="alert-recipients" type="text" wire:model="alertRecipients" @cannot('branding.manage') disabled @endcannot placeholder="you@example.com" data-test="order-alert-recipients"
                   class="mt-1 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
            @error('alertRecipients') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
        </div>

        <fieldset class="space-y-2">
            <legend class="text-xs font-bold text-zinc-800 dark:text-zinc-200">Send an alert for</legend>
            @foreach (\App\Alerts\OrderAlerts::KINDS as $kind => $label)
                @continue($kind === 'makers' && ! config('makers.enabled'))
                <label class="flex items-center gap-2 text-sm text-zinc-700 dark:text-zinc-300">
                    <input type="checkbox" wire:model="alertKinds" value="{{ $kind }}" @cannot('branding.manage') disabled @endcannot class="rounded border-zinc-300 dark:border-zinc-600" />
                    {{ $label }}
                </label>
            @endforeach
        </fieldset>

        @can('branding.manage')
            <button type="button" wire:click="saveAlerts" data-test="order-alerts-save" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-bold uppercase tracking-wider text-white hover:bg-zinc-800 dark:bg-zinc-100 dark:text-zinc-900">Save order alerts</button>
        @else
            <p class="text-xs text-zinc-500">Changing these needs the Branding: manage permission.</p>
        @endcan
    </div>
</div>
