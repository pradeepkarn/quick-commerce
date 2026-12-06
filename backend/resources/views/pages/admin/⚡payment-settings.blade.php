<?php

namespace App\Livewire\Admin;

use App\Models\Admin;
use App\Payments\Contracts\PaymentGatewayInterface;
use App\Payments\Services\PaymentGatewayManager;
use App\Payments\Services\PaymentSettingsService;
use App\Support\AdminPermissions;
use App\Support\SchedulerHeartbeat;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin')] #[Title('Payment Settings')] class extends Component {
    public bool $cod_enabled = true;

    public string $cod_max_order_rupees = '';

    public bool $online_enabled = false;

    public string $online_gateway = '';

    public string $mode = 'test';

    public int $pending_expiry_minutes = 30;

    /** Cancellation fee after a free window (docs/prompts/cancellation-fee.md) */
    public bool $cancel_fee_enabled = false;

    public string $cancel_free_minutes = '60';

    public string $cancel_fee_percent = '2';

    public string $cancel_fee_gst_percent = '18';

    /** Hold, then capture (docs/prompts/hold-capture.md) */
    public bool $hold_enabled = false;

    public string $hold_capture_after_hours = '72';

    public string $hold_gateway_expiry_minutes = '5760';

    public function mount(PaymentSettingsService $settings): void
    {
        $this->authorize(AdminPermissions::PAYMENTS_MANAGE);

        $current = $settings->get();
        $this->cod_enabled = $current->codEnabled;
        $this->cod_max_order_rupees = $current->codMaxOrderPaise === null ? '' : (string) intdiv($current->codMaxOrderPaise, 100);
        $this->online_enabled = $current->onlineEnabled;
        $this->online_gateway = (string) ($current->onlineGateway ?? (($this->onlineGateways[0] ?? null)?->code() ?? ''));
        $this->mode = $current->mode->value;
        $this->pending_expiry_minutes = $current->pendingExpiryMinutes;
        $this->cancel_fee_enabled = $current->cancelFeeEnabled;
        $this->cancel_free_minutes = (string) $current->cancelFreeMinutes;
        $this->cancel_fee_percent = rtrim(rtrim(number_format($current->cancelFeePercent, 2, '.', ''), '0'), '.');
        $this->hold_enabled = $current->holdEnabled;
        $this->hold_capture_after_hours = (string) $current->holdCaptureAfterHours;
        $this->hold_gateway_expiry_minutes = (string) $current->holdGatewayExpiryMinutes;
        $this->cancel_fee_gst_percent = rtrim(rtrim(number_format($current->cancelFeeGstPercent, 2, '.', ''), '0'), '.');
    }

    public function saveHold(PaymentSettingsService $settings): void
    {
        $this->authorize(AdminPermissions::PAYMENTS_MANAGE);

        /** @var Admin $admin */
        $admin = auth('admin')->user();

        try {
            $settings->updateHold([
                'hold_enabled' => $this->hold_enabled,
                'hold_capture_after_hours' => $this->hold_capture_after_hours,
                'hold_gateway_expiry_minutes' => $this->hold_gateway_expiry_minutes,
            ], $admin);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->resetErrorBag();
        session()->flash('success', $this->hold_enabled
            ? 'Hold, then capture saved and switched on for new online payments.'
            : 'Hold, then capture saved. It is switched off: online payments are captured at once.');
    }

    public function saveCancellation(PaymentSettingsService $settings): void
    {
        $this->authorize(AdminPermissions::PAYMENTS_MANAGE);

        /** @var Admin $admin */
        $admin = auth('admin')->user();

        try {
            $settings->updateCancellation([
                'cancel_fee_enabled' => $this->cancel_fee_enabled,
                'cancel_free_minutes' => $this->cancel_free_minutes,
                'cancel_fee_percent' => $this->cancel_fee_percent,
                'cancel_fee_gst_percent' => $this->cancel_fee_gst_percent,
            ], $admin);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->resetErrorBag();
        session()->flash('success', $this->cancel_fee_enabled
            ? 'Cancellation fee saved and switched on.'
            : 'Cancellation fee saved. It is switched off: customers get everything back whenever they cancel.');
    }

    /**
     * @return list<PaymentGatewayInterface>
     */
    #[Computed]
    public function onlineGateways(): array
    {
        return app(PaymentGatewayManager::class)->online();
    }

    #[Computed]
    public function schedulerLastRanAt(): ?Carbon
    {
        return SchedulerHeartbeat::lastRanAt();
    }

    public function save(PaymentSettingsService $settings): void
    {
        $this->authorize(AdminPermissions::PAYMENTS_MANAGE);

        /** @var Admin $admin */
        $admin = auth('admin')->user();

        $limit = trim(str_replace([',', '₹'], '', $this->cod_max_order_rupees));

        try {
            $settings->update([
                'cod_enabled' => $this->cod_enabled,
                'cod_max_order_rupees' => $limit === '' ? null : $limit,
                'online_enabled' => $this->online_enabled,
                'online_gateway' => $this->online_gateway === '' ? null : $this->online_gateway,
                'mode' => $this->mode,
                'pending_expiry_minutes' => $this->pending_expiry_minutes,
            ], $admin);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->resetErrorBag();
        session()->flash('success', 'Payment settings saved. Checkout uses them from now on.');
    }
}; ?>


<div class="max-w-3xl space-y-6">
    @php
        $inputClass = 'w-full rounded-xl border border-zinc-200 bg-zinc-50 px-3.5 py-2 text-sm text-zinc-900 focus:border-zinc-900 focus:bg-white focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:focus:border-white';
        $cardClass = 'rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900';
        $lastRan = $this->schedulerLastRanAt;
        $schedulerOk = \App\Support\SchedulerHeartbeat::isHealthy();
    @endphp
    <div>
        <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Payment Settings</h1>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
            Choose how customers can pay at checkout. Gateway keys are kept in the server's <code class="text-xs">.env</code> file, never here.
            The gateway's charge to sellers is set per payment method in <a href="{{ route('admin.fees.index') }}" wire:navigate class="font-medium text-sky-700 hover:underline dark:text-sky-400">Fee Schedules</a> (collection fee).
        </p>
    </div>

    @if (session()->has('success'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('success') }}</div>
    @endif

    <form wire:submit="save" class="space-y-6">
        {{-- Cash on delivery --}}
        <section class="{{ $cardClass }} space-y-4">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Cash on Delivery</h2>

            <label class="flex items-start gap-3">
                <input type="checkbox" wire:model.live="cod_enabled" class="mt-0.5 h-4 w-4 rounded border-zinc-300 text-zinc-900" />
                <span>
                    <span class="block text-sm font-medium text-zinc-900 dark:text-white">Offer Cash on Delivery</span>
                    <span class="block text-xs text-zinc-500 dark:text-zinc-400">Customers pay the courier in cash or UPI when the order arrives.</span>
                </span>
            </label>
            @error('cod_enabled') <p class="text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror

            <div class="sm:w-1/2">
                <label for="cod_max_order_rupees" class="mb-1 block text-xs font-semibold text-zinc-700 dark:text-zinc-300">Maximum order value for COD (₹)</label>
                <input id="cod_max_order_rupees" type="text" inputmode="numeric" wire:model="cod_max_order_rupees" placeholder="No limit" @disabled(! $cod_enabled) class="{{ $inputClass }} disabled:opacity-50" />
                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Leave blank for no limit. Orders above this can only be paid online.</p>
                @error('cod_max_order_rupees') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
            </div>
        </section>

        {{-- Online payments --}}
        <section class="{{ $cardClass }} space-y-4">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Online payments</h2>

            @if ($this->onlineGateways === [])
                <p class="rounded-xl border border-zinc-200 bg-zinc-50 p-3 text-sm text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800/60 dark:text-zinc-300">
                    No online payment gateway is set up yet, so only Cash on Delivery can be offered.
                </p>
            @else
                <label class="flex items-start gap-3">
                    <input type="checkbox" wire:model.live="online_enabled" class="mt-0.5 h-4 w-4 rounded border-zinc-300 text-zinc-900" />
                    <span>
                        <span class="block text-sm font-medium text-zinc-900 dark:text-white">Offer online payment</span>
                        <span class="block text-xs text-zinc-500 dark:text-zinc-400">UPI, cards, netbanking and wallets, paid at checkout.</span>
                    </span>
                </label>
                @error('online_enabled') <p class="text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="online_gateway" class="mb-1 block text-xs font-semibold text-zinc-700 dark:text-zinc-300">Gateway</label>
                        <select id="online_gateway" wire:model="online_gateway" class="{{ $inputClass }}">
                            @foreach ($this->onlineGateways as $gateway)
                                <option value="{{ $gateway->code() }}">{{ $gateway->label() }}</option>
                            @endforeach
                        </select>
                        @error('online_gateway') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="pending_expiry_minutes" class="mb-1 block text-xs font-semibold text-zinc-700 dark:text-zinc-300">Cancel unpaid orders after (minutes)</label>
                        <input id="pending_expiry_minutes" type="number" min="10" max="1440" wire:model="pending_expiry_minutes" class="{{ $inputClass }}" />
                        @error('pending_expiry_minutes') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
                    </div>
                </div>

                <table class="w-full text-left text-xs">
                    <thead class="text-zinc-500 dark:text-zinc-400">
                        <tr><th class="py-1 font-semibold">Gateway</th><th class="py-1 font-semibold">Test keys</th><th class="py-1 font-semibold">Live keys</th></tr>
                    </thead>
                    <tbody class="text-zinc-800 dark:text-zinc-200">
                        @foreach ($this->onlineGateways as $gateway)
                            <tr class="border-t border-zinc-100 dark:border-zinc-800">
                                <td class="py-1.5">{{ $gateway->label() }}</td>
                                @foreach ([\App\Payments\Enums\PaymentMode::Test, \App\Payments\Enums\PaymentMode::Live] as $keyMode)
                                    <td class="py-1.5">
                                        @if ($gateway->isConfigured($keyMode))
                                            <span class="font-medium text-emerald-700 dark:text-emerald-400">Set</span>
                                        @else
                                            <span class="text-zinc-500">Not set</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                @foreach ($this->onlineGateways as $gateway)
                    <div class="rounded-xl border border-zinc-200 bg-zinc-50 p-3 text-xs text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800/60 dark:text-zinc-300">
                        <p class="font-semibold text-zinc-800 dark:text-zinc-100">{{ $gateway->label() }} webhook</p>
                        <p class="mt-1">Add this URL in the {{ $gateway->label() }} dashboard (Settings → Webhooks) with the same secret as in <code>.env</code>, and tick <code>payment.authorized</code>, <code>payment.captured</code>, <code>payment.failed</code>, <code>order.paid</code>, <code>refund.processed</code> and <code>refund.failed</code>:</p>
                        <p class="mt-1 select-all break-all font-mono text-zinc-900 dark:text-white">{{ route('payments.webhook', ['gateway' => $gateway->code()]) }}</p>
                    </div>
                @endforeach
            @endif
        </section>

        {{-- Mode --}}
        <section class="{{ $cardClass }} space-y-3">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Mode</h2>
            @foreach (\App\Payments\Enums\PaymentMode::cases() as $option)
                <label class="flex items-center gap-3">
                    <input type="radio" wire:model="mode" value="{{ $option->value }}" class="h-4 w-4 border-zinc-300 text-zinc-900" />
                    <span class="text-sm text-zinc-900 dark:text-white">{{ $option->label() }}</span>
                </label>
            @endforeach
            <p class="text-xs text-zinc-500 dark:text-zinc-400">Live mode can only be chosen on the live site.</p>
            @error('mode') <p class="text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
        </section>

        <div class="flex justify-end">
            <button type="submit" class="rounded-xl bg-zinc-900 px-5 py-2 text-sm font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100">Save</button>
        </div>
    </form>

    {{-- Cancellation fee after a free window --}}
    <form wire:submit="saveCancellation" class="{{ $cardClass }} space-y-4" data-test="cancellation-fee">
        <div>
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Cancellation fee</h2>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                When a customer cancels an order they paid online after the free window, the payment gateway's charge on it is kept
                and the rest refunded. Never for cash on delivery, or when the seller or {{ brand_name() }} cancels (they always get everything back).
                Update the Cancellation &amp; Refund policy page before switching this on.
            </p>
        </div>

        <label class="flex items-start gap-3">
            <input type="checkbox" wire:model="cancel_fee_enabled" class="mt-0.5 h-4 w-4 rounded border-zinc-300 text-zinc-900" data-test="cancel-fee-enabled" />
            <span>
                <span class="block text-sm font-medium text-zinc-900 dark:text-white">Keep the gateway charge after the free window</span>
                <span class="block text-xs text-zinc-500 dark:text-zinc-400">Off: customers get everything back whenever they cancel, as now.</span>
            </span>
        </label>

        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <label for="cancel_free_minutes" class="mb-1 block text-xs font-semibold text-zinc-700 dark:text-zinc-300">Free window after paying (minutes)</label>
                <input id="cancel_free_minutes" type="number" min="0" wire:model="cancel_free_minutes" class="{{ $inputClass }}" />
                @error('cancel_free_minutes') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="cancel_fee_percent" class="mb-1 block text-xs font-semibold text-zinc-700 dark:text-zinc-300">Gateway charge if not known (%)</label>
                <input id="cancel_fee_percent" type="number" step="0.01" min="0" wire:model="cancel_fee_percent" class="{{ $inputClass }}" />
                @error('cancel_fee_percent') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="cancel_fee_gst_percent" class="mb-1 block text-xs font-semibold text-zinc-700 dark:text-zinc-300">GST on that charge (%)</label>
                <input id="cancel_fee_gst_percent" type="number" step="0.01" min="0" wire:model="cancel_fee_gst_percent" class="{{ $inputClass }}" />
                @error('cancel_fee_gst_percent') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
            </div>
        </div>
        <p class="text-xs text-zinc-500 dark:text-zinc-400">The charge kept is what Razorpay actually charged on that payment (its fee with GST). The two percents are used only when that is not known.</p>

        <div class="flex justify-end">
            <button type="submit" class="rounded-xl bg-zinc-900 px-5 py-2 text-sm font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100" data-test="save-cancellation-fee">Save cancellation fee</button>
        </div>
    </form>

    {{-- Hold, then capture --}}
    <form wire:submit="saveHold" class="{{ $cardClass }} space-y-4" data-test="hold-capture">
        <div>
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Hold, then capture</h2>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                Online payments are only authorised at checkout and captured when the order is packed, so a customer who cancels
                before that costs no gateway fee. Check in the Razorpay Dashboard that manual capture is allowed and how long a hold may last first.
                Only new payments use it.
            </p>
        </div>

        <label class="flex items-start gap-3">
            <input type="checkbox" wire:model="hold_enabled" class="mt-0.5 h-4 w-4 rounded border-zinc-300 text-zinc-900" data-test="hold-enabled" />
            <span>
                <span class="block text-sm font-medium text-zinc-900 dark:text-white">Hold online payments until the order is packed</span>
                <span class="block text-xs text-zinc-500 dark:text-zinc-400">Off: payments are captured as soon as they are made, as now.</span>
            </span>
        </label>

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="hold_capture_after_hours" class="mb-1 block text-xs font-semibold text-zinc-700 dark:text-zinc-300">Capture anyway after (hours)</label>
                <input id="hold_capture_after_hours" type="number" min="1" wire:model="hold_capture_after_hours" class="{{ $inputClass }}" />
                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Even if nothing is packed by then.</p>
                @error('hold_capture_after_hours') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="hold_gateway_expiry_minutes" class="mb-1 block text-xs font-semibold text-zinc-700 dark:text-zinc-300">Razorpay hold (minutes)</label>
                <input id="hold_gateway_expiry_minutes" type="number" min="60" wire:model="hold_gateway_expiry_minutes" class="{{ $inputClass }}" />
                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">After this Razorpay gives an uncaptured payment back. 5760 = 4 days.</p>
                @error('hold_gateway_expiry_minutes') <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
            </div>
        </div>

        <div class="flex justify-end">
            <button type="submit" class="rounded-xl bg-zinc-900 px-5 py-2 text-sm font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100" data-test="save-hold-capture">Save hold, then capture</button>
        </div>
    </form>

    {{-- Scheduler --}}
    <section class="{{ $cardClass }}">
        <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Scheduler</h2>
        @if ($schedulerOk)
            <p class="mt-2 text-sm text-emerald-700 dark:text-emerald-400">Running. Last ran {{ $lastRan?->diffForHumans() }}.</p>
        @else
            <p class="mt-2 text-sm text-amber-700 dark:text-amber-400">
                {{ $lastRan ? 'Not running since '.$lastRan->diffForHumans().'.' : 'No run seen yet.' }}
                The server needs a cron job running <code class="text-xs">php artisan schedule:run</code> every minute. Settlements, payouts, shipment tracking and cancelling unpaid orders depend on it.
            </p>
        @endif
    </section>
</div>
