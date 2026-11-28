<?php

namespace App\Livewire\Admin;

use App\Payments\Enums\PaymentAttemptStatus;
use App\Payments\Models\Payment;
use App\Payments\Models\PaymentReconciliation;
use App\Payments\Services\OnlinePaymentService;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.admin')] #[Title('Payments')] class extends Component {
    use WithPagination;

    #[Url]
    public string $status = 'all';

    #[Url]
    public string $search = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function mount(): void
    {
        $this->authorize(AdminPermissions::PAYMENTS_VIEW);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['status', 'search', 'from', 'to'], true)) {
            $this->resetPage();
        }
    }

    /**
     * @return LengthAwarePaginator<int, Payment>
     */
    #[Computed]
    public function payments(): LengthAwarePaginator
    {
        // Admin keeps the link to test and archived orders too
        return Payment::with(['order' => fn ($q) => $q->withoutGlobalScope(\App\Orders\Models\Order::HIDDEN_ORDERS_SCOPE)])
            ->when($this->status === 'flagged', fn (Builder $q) => $q->whereNotNull('flag')->whereNull('flag_resolved_at'))
            ->when(PaymentAttemptStatus::tryFrom($this->status) !== null, fn (Builder $q) => $q->where('status', $this->status))
            ->when(filled($this->search), function (Builder $q) {
                $term = trim($this->search);
                $q->where(fn (Builder $sub) => $sub
                    ->where('gateway_order_id', $term)
                    ->orWhere('gateway_payment_id', $term)
                    ->orWhereHas('order', fn (Builder $o) => $o->where('order_number', 'like', "%{$term}%")));
            })
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->from) === 1, fn (Builder $q) => $q->where('created_at', '>=', $this->from.' 00:00:00'))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->to) === 1, fn (Builder $q) => $q->where('created_at', '<=', $this->to.' 23:59:59'))
            ->latest()
            ->paginate(25);
    }

    #[Computed]
    public function openFlags(): int
    {
        return Payment::whereNotNull('flag')->whereNull('flag_resolved_at')->count();
    }

    #[Computed]
    public function lastReconciliation(): ?PaymentReconciliation
    {
        return PaymentReconciliation::latest('for_date')->first();
    }

    public function recheck(string $paymentId, OnlinePaymentService $payments): void
    {
        $this->authorize(AdminPermissions::PAYMENTS_MANAGE);

        /** @var Payment $payment */
        $payment = Payment::findOrFail($paymentId);

        try {
            $fresh = $payments->recheck($payment);
        } catch (\Throwable $e) {
            session()->flash('payment_error', 'Could not reach the gateway: '.$e->getMessage());

            return;
        }

        AdminActivityLogger::log('payments.rechecked', $fresh, ['status' => $fresh->status->value]);
        session()->flash('payment_success', "Checked with the gateway: {$fresh->status->label()}.");
        unset($this->payments, $this->openFlags);
    }

    public function resolveFlag(string $paymentId): void
    {
        $this->authorize(AdminPermissions::PAYMENTS_MANAGE);

        /** @var Payment $payment */
        $payment = Payment::findOrFail($paymentId);
        if ($payment->flag === null || $payment->flag_resolved_at !== null) {
            return;
        }

        $payment->update(['flag_resolved_at' => now(), 'flag_resolved_by_admin_id' => (int) auth('admin')->id()]);
        AdminActivityLogger::log('payments.flag_resolved', $payment, ['flag' => $payment->flag]);
        session()->flash('payment_success', 'Marked as resolved.');
        unset($this->payments, $this->openFlags);
    }
}; ?>

<div class="space-y-6">
    @php
        $canManage = (bool) auth('admin')->user()?->can(\App\Support\AdminPermissions::PAYMENTS_MANAGE);
        $recon = $this->lastReconciliation;
        $flagLabels = [
            'late_capture' => 'Paid after cancellation (refunded)',
            'duplicate_capture' => 'Paid twice (second refunded)',
            'amount_mismatch' => 'Amount does not match the order',
            'refund_failed' => 'Automatic refund failed',
            'not_at_gateway' => 'Not found at the gateway',
            'hold_expired' => 'Hold ran out before capture (not paid)',
            'capture_failed' => 'Capturing the held payment keeps failing',
        ];
    @endphp

    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-extrabold text-zinc-900 dark:text-white">Payments</h1>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Online payment attempts for orders. Cash on Delivery orders have none.</p>
        </div>
        @can(\App\Support\AdminPermissions::PAYMENTS_MANAGE)
            <a href="{{ route('admin.payments.settings') }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400">Payment Settings</a>
        @endcan
    </div>

    @if (session('payment_success'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs font-semibold text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/50 dark:text-emerald-300">{{ session('payment_success') }}</div>
    @endif
    @if (session('payment_error'))
        <div class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs font-semibold text-red-800 dark:border-red-900/50 dark:bg-red-950/50 dark:text-red-300">{{ session('payment_error') }}</div>
    @endif

    <div class="grid gap-3 sm:grid-cols-2">
        <div class="rounded-2xl border p-4 text-xs {{ $this->openFlags > 0 ? 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200' : 'border-zinc-200 bg-white text-zinc-600 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-300' }}" data-test="open-flags">
            <p class="font-bold">{{ $this->openFlags }} payment(s) need a look</p>
            <p class="mt-1">Late or double payments, amount mismatches, failed automatic refunds, payments the gateway did not report.</p>
            @if ($this->openFlags > 0)
                <button type="button" wire:click="$set('status', 'flagged')" class="mt-2 font-semibold underline">Show them</button>
            @endif
        </div>
        <div class="rounded-2xl border border-zinc-200 bg-white p-4 text-xs text-zinc-600 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-300" data-test="last-reconciliation">
            <p class="font-bold text-zinc-900 dark:text-white">Daily check with the gateway</p>
            @if ($recon)
                <p class="mt-1">{{ $recon->for_date->format('j M Y') }}: {{ $recon->gateway_captured }} paid at {{ ucfirst($recon->gateway) }}, {{ $recon->matched }} matched, {{ count($recon->issues) }} issue(s).</p>
                @foreach (array_slice($recon->issues, 0, 5) as $issue)
                    <p class="mt-1 text-amber-700 dark:text-amber-400">{{ $issue['gateway_payment_id'] ?? $issue['gateway_order_id'] }} · ₹{{ number_format($issue['amount_paise'] / 100, 2) }} · {{ $issue['note'] }}</p>
                @endforeach
            @else
                <p class="mt-1">Not run yet. It runs every morning for the day before.</p>
            @endif
        </div>
    </div>

    <div class="flex flex-col gap-2 sm:flex-row">
        <select wire:model.live="status" data-test="payment-status-filter" class="rounded-lg border border-zinc-300 bg-white p-2 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-900 dark:text-white">
            <option value="all">All</option>
            <option value="flagged">Needs a look</option>
            @foreach (\App\Payments\Enums\PaymentAttemptStatus::cases() as $case)
                <option value="{{ $case->value }}">{{ $case->label() }}</option>
            @endforeach
        </select>
        <input type="search" wire:model.live.debounce.400ms="search" placeholder="Order number or gateway id" class="flex-1 rounded-lg border border-zinc-300 bg-white p-2 text-xs dark:border-zinc-700 dark:bg-zinc-900 dark:text-white" />
        <input type="date" wire:model.live="from" aria-label="From" class="rounded-lg border border-zinc-300 bg-white p-2 text-xs dark:border-zinc-700 dark:bg-zinc-900 dark:text-white" />
        <input type="date" wire:model.live="to" aria-label="To" class="rounded-lg border border-zinc-300 bg-white p-2 text-xs dark:border-zinc-700 dark:bg-zinc-900 dark:text-white" />
    </div>

    <div class="space-y-3">
        @forelse ($this->payments as $payment)
            <div wire:key="payment-{{ $payment->id }}" data-test="payment-row-{{ $payment->id }}" class="rounded-2xl border border-zinc-200 bg-white p-4 text-xs shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                    <div class="space-y-0.5">
                        <p>
                            @if ($payment->order)
                                <a href="{{ route('admin.orders.show', $payment->order) }}" wire:navigate class="font-bold text-zinc-900 hover:underline dark:text-white">Order {{ $payment->order->order_number }}</a>
                            @endif
                            <span class="ml-2 font-semibold text-zinc-900 dark:text-white">₹{{ number_format($payment->amount_paise / 100, 2) }}</span>
                            <span class="ml-2 text-zinc-500">{{ ucfirst($payment->gateway) }}{{ $payment->method_detail ? ' · '.strtoupper($payment->method_detail) : '' }}{{ $payment->mode->value === 'test' ? ' · test' : '' }}</span>
                        </p>
                        <p class="font-mono text-zinc-500">{{ $payment->gateway_order_id }}{{ $payment->gateway_payment_id ? ' · '.$payment->gateway_payment_id : '' }}</p>
                        <p class="text-zinc-500">
                            Started @datetime($payment->created_at)
                            @if ($payment->held_at)
                                · paid (held) @datetime($payment->held_at)
                            @endif
                            @if ($payment->captured_at)
                                · {{ $payment->held_at ? 'captured' : 'paid' }} @datetime($payment->captured_at)
                            @endif
                        </p>
                        @if ($payment->isHeld())
                            <p class="text-sky-700 dark:text-sky-400" data-test="payment-held">Held: captured when the order is packed, or by @datetime($payment->capture_by) at the latest{{ $payment->capture_error ? '. Last capture failed: '.$payment->capture_error : '' }}</p>
                        @elseif ($payment->hold_released_at)
                            <p class="text-zinc-500" data-test="payment-released">Hold released @datetime($payment->hold_released_at): never captured</p>
                        @endif
                        @if ($payment->failure_reason)
                            <p class="text-red-600 dark:text-red-400">{{ $payment->failure_reason }}</p>
                        @endif
                        @if ($payment->flag)
                            <p class="{{ $payment->flag_resolved_at ? 'text-zinc-500' : 'text-amber-700 dark:text-amber-400' }}" data-test="payment-flag">
                                <strong>{{ $flagLabels[$payment->flag] ?? $payment->flag }}</strong>{{ $payment->flag_note ? ': '.$payment->flag_note : '' }}
                                @if ($payment->flag_resolved_at) · resolved @datetime($payment->flag_resolved_at) @endif
                            </p>
                        @endif
                    </div>
                    <div class="flex shrink-0 flex-col items-start gap-2 sm:items-end">
                        <span class="rounded-lg bg-zinc-100 px-2.5 py-1 font-bold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">{{ $payment->status->label() }}</span>
                        @if ($canManage)
                            <div class="flex gap-2">
                                <button type="button" wire:click="recheck('{{ $payment->id }}')" wire:loading.attr="disabled" data-test="recheck-btn" class="rounded-lg border border-zinc-300 px-2.5 py-1 font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200">Check with {{ ucfirst($payment->gateway) }}</button>
                                @if ($payment->flag && ! $payment->flag_resolved_at)
                                    <button type="button" wire:click="resolveFlag('{{ $payment->id }}')" wire:confirm="Mark this as dealt with?" data-test="resolve-flag-btn" class="rounded-lg border border-amber-300 px-2.5 py-1 font-semibold text-amber-800 hover:bg-amber-50 dark:border-amber-800 dark:text-amber-300">Mark resolved</button>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @empty
            <p class="text-xs text-zinc-500 dark:text-zinc-400">No payments here.</p>
        @endforelse
    </div>

    {{ $this->payments->links() }}
</div>
