<?php

use App\Models\CustomerOrder;
use App\Models\CustomerOrderRefund;
use App\Models\CustomerOrderTransaction;
use App\Models\Listing;
use App\Models\Rider;
use App\Orders\Services\AppOrderAdminActions;
use App\Orders\Services\AppOrderItemRefunds;
use App\Payments\Services\AppOrderPaymentService;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One app order in Admin -> Orders: what was ordered and paid, the delivery, invoices, and the team's actions —
 * move it along, send a rider, cancel before pickup, or refund items after delivery (the seller pays).
 */
new #[Layout('layouts.admin')] #[Title('Order')] class extends Component
{
    public CustomerOrder $order;

    public string $dispatchChoice = '';

    public string $cancelReason = '';

    public string $cancelNote = '';

    /** @var array<int|string, string> order item id => units to refund */
    public array $refundUnits = [];

    public string $refundReason = '';

    public string $refundNote = '';

    /** @var array<string, string> refund transaction id => how the team paid it (UPI reference) */
    public array $manualReference = [];

    public function mount(CustomerOrder $order): void
    {
        Gate::authorize(AdminPermissions::ORDERS_VIEW);
        $this->order = $order;
    }

    #[Computed]
    public function detail(): CustomerOrder
    {
        return CustomerOrder::query()
            ->with(['user', 'items', 'transactions', 'delivery.rider', 'invoices', 'creditNotes', 'refunds.admin'])
            ->findOrFail($this->order->id);
    }

    /** @return array<int, int> order item id => units already refunded */
    #[Computed]
    public function refundedUnits(): array
    {
        return app(AppOrderItemRefunds::class)->refundedUnits($this->detail);
    }

    /** @return array<int, string> order item id => store name */
    #[Computed]
    public function storeOfItem(): array
    {
        return Listing::query()->with('sellerProfile:id,store_name')
            ->whereIn('id', $this->detail->items->pluck('listing_id'))->get()
            ->mapWithKeys(fn (Listing $l) => [$l->id => (string) $l->sellerProfile?->store_name])
            ->pipe(fn ($stores) => $this->detail->items->mapWithKeys(fn ($item) => [$item->id => (string) ($stores[$item->listing_id] ?? '')]))
            ->all();
    }

    #[Computed]
    public function refundable(): int
    {
        return app(AppOrderPaymentService::class)->refundableAmount($this->detail);
    }

    /** Only riders this order's delivery mode allows: the merchant's own riders, or the platform pool. */
    #[Computed]
    public function availableRiders()
    {
        $eligibility = app(\App\Delivery\Services\RiderEligibility::class);

        return Rider::query()->where('is_active', true)->orderByDesc('is_online')->orderBy('name')->get()
            ->filter(fn (Rider $rider) => $eligibility->allows($rider, $this->detail))->values();
    }

    public function nextStatus(): ?string
    {
        return AppOrderAdminActions::nextStatus($this->detail->status);
    }

    public function canCancel(): bool
    {
        return in_array($this->detail->status, \App\Orders\Services\AppOrderCancellation::ADMIN_CANCELLABLE, true);
    }

    public function advance(): void
    {
        Gate::authorize(AdminPermissions::ORDERS_MANAGE);
        $this->run(function () {
            $order = app(AppOrderAdminActions::class)->advance($this->detail, $this->detail->status);
            AdminActivityLogger::log('app_orders.status_advanced', $order, ['status' => $order->status]);

            return 'Moved to '.str_replace('_', ' ', $order->status).'.';
        });
    }

    public function assignDelivery(): void
    {
        Gate::authorize(AdminPermissions::ORDERS_MANAGE);
        $this->run(function () {
            $order = app(AppOrderAdminActions::class)->assignDelivery($this->detail, $this->dispatchChoice);
            AdminActivityLogger::log('app_orders.delivery_assigned', $order, ['choice' => $this->dispatchChoice]);
            $this->dispatchChoice = '';

            return 'Delivery assigned.';
        });
    }

    public function cancel(): void
    {
        Gate::authorize(AdminPermissions::ORDERS_MANAGE);
        $this->run(function () {
            $order = app(AppOrderAdminActions::class)->cancel($this->detail, $this->cancelReason, $this->cancelNote);
            AdminActivityLogger::log('app_orders.cancelled', $order, ['reason' => $this->cancelReason]);
            $this->reset('cancelReason', 'cancelNote');

            return $order->payment_status === 'refunded' || $order->transactions()->where('type', 'refund')->exists()
                ? 'Cancelled. The payment is being refunded in full.'
                : 'Cancelled.';
        });
    }

    public function refund(): void
    {
        Gate::authorize(AdminPermissions::REFUNDS_MANAGE);
        $this->run(function () {
            $refund = app(AppOrderItemRefunds::class)->refund(
                $this->detail, $this->refundUnits, $this->refundReason, $this->refundNote, Auth::guard('admin')->id(),
            );
            AdminActivityLogger::log('app_orders.items_refunded', $this->detail, [
                'refund_id' => $refund->id, 'amount' => $refund->amount, 'reason' => $refund->reason_code,
            ]);
            $this->reset('refundUnits', 'refundReason', 'refundNote');

            return 'Refund of ₹'.number_format($refund->amount / 100, 2).' recorded'
                .($refund->transaction?->gateway === AppOrderPaymentService::GATEWAY_MANUAL ? '. Pay the customer, then mark it paid below.' : ' and sent to the customer.');
        });
    }

    public function markRefundPaid(string $transactionId): void
    {
        Gate::authorize(AdminPermissions::REFUNDS_MANAGE);
        $this->resetErrorBag();
        $reference = trim((string) ($this->manualReference[$transactionId] ?? ''));
        if ($reference === '') {
            $this->addError('manualReference.'.$transactionId, 'Enter the UPI or bank reference.');

            return;
        }

        $transaction = CustomerOrderTransaction::query()->where('customer_order_id', $this->order->id)->findOrFail($transactionId);
        app(AppOrderPaymentService::class)->markManualRefundPaid($transaction, $reference);
        AdminActivityLogger::log('app_orders.refund_paid', $this->detail, ['transaction_id' => $transactionId, 'reference' => $reference]);
        unset($this->manualReference[$transactionId]);
        $this->flash('Refund marked paid.');
    }

    /**
     * @param  callable(): string  $action
     */
    private function run(callable $action): void
    {
        $this->resetErrorBag();
        try {
            $message = $action();
        } catch (DomainException $e) {
            session()->flash('order_error', $e->getMessage());
            unset($this->detail);

            return;
        }
        $this->flash($message);
    }

    private function flash(string $message): void
    {
        session()->flash('order_status', $message);
        unset($this->detail, $this->refundedUnits, $this->refundable);
    }
}; ?>

@php
    $o = $this->detail;
    $address = $o->address_snapshot ?? [];
    $statusClass = match (true) {
        in_array($o->status, ['cancelled', 'refunded'], true) => 'bg-red-50 text-red-700 dark:bg-red-950/50 dark:text-red-300',
        $o->status === 'delivered' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300',
        default => 'bg-indigo-50 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300',
    };
    $card = 'rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900';
    $h3 = 'text-xs font-bold uppercase tracking-wider text-zinc-400';
    $input = 'rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white';
    $button = 'rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900';
@endphp

<div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <a href="{{ route('admin.orders.index') }}" wire:navigate class="text-xs font-semibold text-zinc-500 hover:text-zinc-900 dark:hover:text-white">&larr; Orders</a>
            <h1 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white" data-test="order-number">{{ $o->order_number }}</h1>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Placed @datetime($o->created_at) · {{ strtoupper($o->payment_method) }} · {{ str_replace('_', ' ', $o->payment_status) }}</p>
        </div>
        <span class="inline-flex self-start rounded-full px-3 py-1 text-xs font-bold uppercase {{ $statusClass }}" data-test="order-status">{{ str_replace('_', ' ', $o->status) }}</span>
    </div>

    @if (session('order_status'))
        <p class="rounded-lg bg-emerald-50 p-3 text-xs font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300" data-test="order-flash">{{ session('order_status') }}</p>
    @endif
    @if (session('order_error'))
        <p class="rounded-lg bg-red-50 p-3 text-xs font-semibold text-red-700 dark:bg-red-950/40 dark:text-red-300" data-test="order-error">{{ session('order_error') }}</p>
    @endif

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            {{-- Items, with what has been refunded --}}
            <div class="{{ $card }}">
                <h3 class="{{ $h3 }} mb-3">Items</h3>
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-zinc-100 text-zinc-400 dark:border-zinc-800">
                        <tr>
                            <th class="py-2">Item</th>
                            <th class="py-2">Store</th>
                            <th class="py-2 text-right">Qty</th>
                            <th class="py-2 text-right">Price</th>
                            <th class="py-2 text-right">Total</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($o->items as $item)
                            @php $refunded = $this->refundedUnits[$item->id] ?? 0; @endphp
                            <tr data-test="order-item">
                                <td class="py-2">
                                    <div class="font-semibold text-zinc-900 dark:text-white">{{ $item->product_snapshot['name'] ?? 'Item' }}</div>
                                    <div class="text-zinc-500">{{ $item->variant_snapshot['label'] ?? '' }}</div>
                                    @if ($refunded > 0)
                                        <div class="mt-0.5 font-semibold text-red-600">{{ $refunded }} refunded</div>
                                    @endif
                                </td>
                                <td class="py-2 text-zinc-600 dark:text-zinc-300">{{ $this->storeOfItem[$item->id] ?? '' }}</td>
                                <td class="py-2 text-right">{{ $item->qty }}</td>
                                <td class="py-2 text-right">₹{{ number_format($item->unit_price / 100, 2) }}</td>
                                <td class="py-2 text-right font-semibold">₹{{ number_format($item->line_total / 100, 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <div class="mt-4 space-y-1 border-t border-zinc-100 pt-3 text-xs dark:border-zinc-800">
                    @foreach ((array) ($o->bill_snapshot['lines'] ?? []) as $line)
                        <div class="flex justify-between text-zinc-600 dark:text-zinc-300">
                            <span>{{ $line['label'] ?? $line['code'] ?? '' }}</span>
                            <span>{{ ($line['amount'] ?? 0) < 0 ? '-' : '' }}₹{{ number_format(abs((int) ($line['amount'] ?? 0)) / 100, 2) }}</span>
                        </div>
                    @endforeach
                    <div class="flex justify-between font-bold text-zinc-900 dark:text-white">
                        <span>Total</span><span>₹{{ number_format($o->grand_total / 100, 2) }}</span>
                    </div>
                </div>
            </div>

            {{-- Refund items after delivery: the seller pays --}}
            @if ($o->status === 'delivered')
                @can('refunds.manage')
                    <div class="{{ $card }} space-y-3" data-test="refund-form">
                        <div>
                            <h3 class="{{ $h3 }}">Refund items</h3>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                For items missing, damaged or wrong. The customer gets back what they paid for them
                                ({{ $o->payment_method === 'cod' ? 'you pay them by UPI or bank, then mark it paid' : 'through '.ucfirst((string) $o->transactions->firstWhere('type', 'charge')?->gateway).' at once' }}).
                                The store pays: the items come off its next payout and it issues a GST credit note.
                                Up to ₹{{ number_format($this->refundable / 100, 2) }} can still be refunded.
                            </p>
                        </div>
                        <div class="space-y-2">
                            @foreach ($o->items as $item)
                                @php $left = $item->qty - ($this->refundedUnits[$item->id] ?? 0); @endphp
                                @if ($left > 0)
                                    <label class="flex items-center justify-between gap-3 text-xs">
                                        <span class="text-zinc-700 dark:text-zinc-300">{{ $item->product_snapshot['name'] ?? 'Item' }} <span class="text-zinc-400">({{ $item->variant_snapshot['label'] ?? '' }}, up to {{ $left }})</span></span>
                                        <input type="number" min="0" max="{{ $left }}" wire:model="refundUnits.{{ $item->id }}" placeholder="0" class="{{ $input }} w-20" data-test="refund-units-{{ $item->id }}" />
                                    </label>
                                @endif
                            @endforeach
                        </div>
                        <div class="grid gap-2 sm:grid-cols-2">
                            <select wire:model="refundReason" class="{{ $input }}" data-test="refund-reason">
                                <option value="">Why?</option>
                                @foreach (CustomerOrderRefund::REASONS as $code => $label)
                                    <option value="{{ $code }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <input type="text" wire:model="refundNote" maxlength="500" placeholder="Note (optional)" class="{{ $input }}" />
                        </div>
                        <button type="button" wire:click="refund" wire:confirm="Refund the chosen items? The money goes back to the customer and comes off the store's payout." class="{{ $button }}" data-test="refund-submit">Refund items</button>
                    </div>
                @endcan
            @endif

            {{-- Refunds given --}}
            @if ($o->refunds->isNotEmpty())
                <div class="{{ $card }}">
                    <h3 class="{{ $h3 }} mb-3">Refunds</h3>
                    <div class="space-y-3 text-xs">
                        @foreach ($o->refunds as $refund)
                            <div class="rounded-lg border border-zinc-100 p-3 dark:border-zinc-800" data-test="refund-row">
                                <div class="flex justify-between font-semibold text-zinc-900 dark:text-white">
                                    <span>₹{{ number_format($refund->amount / 100, 2) }} · {{ $refund->reasonLabel() }}</span>
                                    <span class="text-zinc-500">@datetime($refund->created_at)</span>
                                </div>
                                <div class="mt-1 text-zinc-500">
                                    @foreach ($refund->lines as $line)
                                        {{ $line['qty'] }}× {{ $o->items->firstWhere('id', $line['order_item_id'])?->product_snapshot['name'] ?? 'Item' }}@if (! $loop->last), @endif
                                    @endforeach
                                    · by {{ $refund->admin?->name ?? 'admin' }}
                                </div>
                                @if ($refund->note)
                                    <div class="mt-1 text-zinc-600 dark:text-zinc-300">{{ $refund->note }}</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Timeline --}}
            <div class="{{ $card }}">
                <h3 class="{{ $h3 }} mb-3">Timeline</h3>
                <ol class="space-y-1.5 text-xs">
                    @foreach ((array) $o->timeline as $step)
                        <li class="flex justify-between text-zinc-600 dark:text-zinc-300">
                            <span>{{ $step['label'] ?? $step['status'] ?? '' }}</span>
                            <span class="text-zinc-400">@datetime(\Illuminate\Support\Carbon::parse($step['at'] ?? $o->created_at))</span>
                        </li>
                    @endforeach
                </ol>
                @if ($o->cancel_reason_code)
                    <p class="mt-3 text-xs text-red-600">Cancelled: {{ AppOrderAdminActions::CANCEL_REASONS[$o->cancel_reason_code] ?? str_replace('_', ' ', $o->cancel_reason_code) }}{{ $o->cancel_note ? ' — '.$o->cancel_note : '' }}</p>
                @endif
            </div>
        </div>

        <div class="space-y-6">
            {{-- Actions --}}
            @can('orders.manage')
                @if ($this->nextStatus() || $this->canCancel())
                    <div class="{{ $card }} space-y-4">
                        <h3 class="{{ $h3 }}">Actions</h3>
                        @if ($next = $this->nextStatus())
                            <button type="button" wire:click="advance" class="{{ $button }} w-full" data-test="advance">Move to {{ str_replace('_', ' ', $next) }}</button>
                        @endif
                        @if (in_array($o->status, ['placed', 'accepted', 'picking', 'packed', 'rider_assigned'], true))
                            <div class="flex gap-1.5">
                                <select wire:model="dispatchChoice" class="{{ $input }} flex-1" data-test="dispatch-choice">
                                    <option value="">Assign rider...</option>
                                    @foreach ($this->availableRiders as $r)
                                        <option value="rider:{{ $r->id }}">{{ $r->name }} ({{ $r->is_online ? 'Online' : 'Offline' }})</option>
                                    @endforeach
                                    @if ($o->delivery_mode === 'shadowfax')
                                        <option value="shadowfax">Shadowfax Hyperlocal</option>
                                    @endif
                                </select>
                                <button type="button" wire:click="assignDelivery" class="rounded-lg bg-indigo-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-indigo-500" data-test="assign">Assign</button>
                            </div>
                        @endif
                        @if ($this->canCancel())
                            <div class="space-y-2 border-t border-zinc-100 pt-3 dark:border-zinc-800" data-test="cancel-form">
                                <select wire:model="cancelReason" class="{{ $input }} w-full" data-test="cancel-reason">
                                    <option value="">Cancel because...</option>
                                    @foreach (AppOrderAdminActions::CANCEL_REASONS as $code => $label)
                                        <option value="{{ $code }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                                <input type="text" wire:model="cancelNote" maxlength="500" placeholder="Note (optional)" class="{{ $input }} w-full" />
                                <button type="button" wire:click="cancel" wire:confirm="Cancel this order? Stock goes back and an online payment is refunded in full." class="w-full rounded-lg bg-red-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-red-500" data-test="cancel-submit">Cancel order</button>
                            </div>
                        @endif
                    </div>
                @endif
            @endcan

            {{-- Customer and address --}}
            <div class="{{ $card }} space-y-1 text-xs">
                <h3 class="{{ $h3 }} mb-2">Customer</h3>
                <div class="font-semibold text-zinc-900 dark:text-white">{{ $address['receiverName'] ?? $o->user?->name ?? 'Customer' }}</div>
                <div class="text-zinc-500">{{ $address['receiverPhone'] ?? $o->user?->phone }}</div>
                <div class="text-zinc-600 dark:text-zinc-300">{{ collect([$address['houseDetails'] ?? null, $address['area'] ?? null, $address['city'] ?? null, $address['postalCode'] ?? null])->filter()->implode(', ') }}</div>
                @if ($o->user_id)
                    @can('customers.view')
                        <a href="{{ route('admin.customers.show', $o->user_id) }}" wire:navigate class="inline-block pt-1 font-semibold text-emerald-600 hover:underline dark:text-emerald-400">Customer profile &rarr;</a>
                    @endcan
                @endif
            </div>

            {{-- Delivery --}}
            <div class="{{ $card }} space-y-1 text-xs">
                <h3 class="{{ $h3 }} mb-2">Delivery</h3>
                @if ($o->delivery)
                    <div class="text-zinc-700 dark:text-zinc-300">
                        {{ $o->delivery->provider === 'shadowfax' ? 'Shadowfax ('.$o->delivery->external_tracking_id.')' : ($o->delivery->rider?->name ?? 'Waiting for a rider') }}
                        · {{ str_replace('_', ' ', $o->delivery->status) }}
                    </div>
                @else
                    <div class="text-zinc-500">No rider yet.</div>
                @endif
                @if ($o->delivery_otp && ! in_array($o->status, ['delivered', 'cancelled'], true))
                    <div class="text-zinc-500">Delivery code: {{ $o->delivery_otp }}</div>
                @endif
            </div>

            {{-- Payments and refunds --}}
            <div class="{{ $card }} space-y-2 text-xs">
                <h3 class="{{ $h3 }} mb-1">Payments</h3>
                @forelse ($o->transactions as $tx)
                    <div class="border-b border-zinc-100 pb-2 last:border-0 dark:border-zinc-800" data-test="transaction">
                        <div class="flex justify-between">
                            <span class="font-semibold capitalize text-zinc-900 dark:text-white">{{ str_replace('_', ' ', $tx->type) }} · {{ $tx->gateway }}</span>
                            <span>₹{{ number_format($tx->amount / 100, 2) }}</span>
                        </div>
                        <div class="text-zinc-500">{{ $tx->status }}{{ $tx->gateway_refund_id ? ' · '.$tx->gateway_refund_id : '' }}{{ isset($tx->meta['reference']) ? ' · '.$tx->meta['reference'] : '' }}</div>
                        @if ($tx->type === 'refund' && $tx->gateway === AppOrderPaymentService::GATEWAY_MANUAL && $tx->status === 'pending')
                            @can('refunds.manage')
                                <div class="mt-1.5 flex gap-1.5">
                                    <input type="text" wire:model="manualReference.{{ $tx->id }}" placeholder="UPI / bank reference" class="{{ $input }} flex-1" data-test="manual-reference" />
                                    <button type="button" wire:click="markRefundPaid('{{ $tx->id }}')" class="{{ $button }}" data-test="mark-refund-paid">Mark paid</button>
                                </div>
                                @error('manualReference.'.$tx->id) <p class="mt-1 text-red-600">{{ $message }}</p> @enderror
                            @endcan
                        @endif
                    </div>
                @empty
                    <div class="text-zinc-500">{{ $o->payment_method === 'cod' ? 'Cash on delivery.' : 'No payment yet.' }}</div>
                @endforelse
            </div>

            {{-- GST documents --}}
            @if ($o->invoices->isNotEmpty() || $o->creditNotes->isNotEmpty())
                <div class="{{ $card }} space-y-1 text-xs">
                    <h3 class="{{ $h3 }} mb-2">Invoices</h3>
                    @foreach ($o->invoices as $invoice)
                        <div class="flex justify-between" data-test="invoice">
                            <span class="font-mono text-zinc-900 dark:text-white">{{ $invoice->invoice_number }}</span>
                            <span class="text-zinc-500">{{ $invoice->kind === 'goods' ? $invoice->supplier['legal_name'] ?? 'Seller' : 'Platform fees' }} · ₹{{ number_format($invoice->total / 100, 2) }}</span>
                        </div>
                    @endforeach
                    @foreach ($o->creditNotes as $note)
                        <div class="flex justify-between" data-test="credit-note">
                            <span class="font-mono text-red-600">{{ $note->credit_note_number }}</span>
                            <span class="text-zinc-500">Credit note · -₹{{ number_format($note->total / 100, 2) }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
</div>
