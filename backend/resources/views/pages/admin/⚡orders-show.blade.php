<?php

namespace App\Livewire\Admin;

use App\Orders\Data\SellerPickupSnapshot;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\Order;
use App\Orders\Models\SellerOrder;
use App\Orders\Services\OrderService;
use App\Orders\Services\SellerOrderPickupService;
use App\Shipping\Contracts\ShipmentLookupInterface;
use App\Returns\Contracts\ReturnRequestServiceInterface;
use App\Returns\Enums\ReturnReason;
use App\Services\AdminActivityLogger;
use App\Services\AdminOrderActions;
use App\Models\Admin;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.admin')] #[Title('Order Details')] class extends Component
{
    use WithFileUploads;

    public Order $order;

    public int $customerLifetimeOrdersCount = 0;

    public function boot(): void
    {
        Gate::authorize(AdminPermissions::ORDERS_VIEW);
    }

    public function mount(Order|string $order): void
    {
        // Admin also opens test and archived orders, which every other part of the site leaves out
        $id = $order instanceof Order ? $order->id : $order;
        $without = fn ($q) => $q->withoutGlobalScope(SellerOrder::HIDDEN_ORDERS_SCOPE);

        $this->order = Order::includingHiddenOrders()->with([
            'user',
            'sellerOrders' => $without,
            'sellerOrders.items' => $without,
            'sellerOrders.sellerProfile.user',
            'sellerOrders.statusHistories',
        ])->findOrFail($id);
        $order = $this->order;

        $this->customerLifetimeOrdersCount = $order->user_id
            ? Order::where('user_id', $order->user_id)->count()
            : 0;
    }

    public function canViewCustomers(): bool
    {
        return auth('admin')->user()?->can(AdminPermissions::CUSTOMERS_VIEW) ?? false;
    }

    public function canViewSellers(): bool
    {
        return auth('admin')->user()?->can(AdminPermissions::SELLERS_VIEW) ?? false;
    }

    public function maskEmail(?string $email): string
    {
        if (! $email) {
            return '—';
        }

        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return $email;
        }

        $name = $parts[0];
        $domain = $parts[1];

        $maskedName = mb_substr($name, 0, 1).'•••';

        return $maskedName.'@'.$domain;
    }

    public function maskPhone(?string $phone): string
    {
        if (! $phone) {
            return '—';
        }

        $cleaned = preg_replace('/[^\d+]/', '', $phone) ?? '';
        if (strlen($cleaned) <= 4) {
            return str_repeat('•', strlen($cleaned));
        }

        $visibleDigits = substr($cleaned, -4);
        $maskedCount = strlen($cleaned) - 4;

        return str_repeat('•', $maskedCount).$visibleDigits;
    }

    // Return created by an admin outside the normal rules (e.g. after the window), reason required and logged
    public ?string $overrideSellerOrderId = null;

    /** @var array<int, int|string> */
    public array $overrideUnits = [];

    public string $overrideReturnReason = '';

    public string $overridePreference = 'refund';

    public string $overrideNote = '';

    public array $overridePhotos = [];

    public function openOverrideReturn(string $sellerOrderId): void
    {
        Gate::authorize(AdminPermissions::RETURNS_MANAGE);
        abort_unless($this->order->sellerOrders->contains('id', $sellerOrderId), 404);

        $this->overrideSellerOrderId = $sellerOrderId;
        $this->reset(['overrideUnits', 'overrideReturnReason', 'overrideNote', 'overridePhotos']);
    }

    public function createOverrideReturn(ReturnRequestServiceInterface $returns): void
    {
        Gate::authorize(AdminPermissions::RETURNS_MANAGE);
        $this->resetErrorBag();
        if (! $this->overrideSellerOrderId) {
            return;
        }

        $reason = ReturnReason::tryFrom($this->overrideReturnReason);
        if (! $reason) {
            $this->addError('override', 'Choose the return reason.');

            return;
        }

        try {
            $returns->create(
                userId: (int) $this->order->user_id,
                sellerOrderId: $this->overrideSellerOrderId,
                reason: $reason,
                preference: $this->overridePreference,
                units: array_map('intval', $this->overrideUnits),
                photos: $this->overridePhotos,
                overrideByAdminId: (int) auth()->id(),
                overrideReason: $this->overrideNote,
            );

            session()->flash('order_success', "Return created on the customer's behalf; it is in the returns queue.");
            $this->overrideSellerOrderId = null;
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->addError('override', collect($e->errors())->flatten()->first());
        } catch (\DomainException $e) {
            $this->addError('override', $e->getMessage());
        }
    }

    // Changing where one package is collected from (the seller moved with the stock)
    public ?string $pickupEditSellerOrderId = null;

    /** @var array{line1: string, line2: string, city: string, state: string, postal_code: string} */
    public array $pickupForm = ['line1' => '', 'line2' => '', 'city' => '', 'state' => '', 'postal_code' => ''];

    public string $pickupReason = '';

    /**
     * Whether a package can still be collected from somewhere else: not yet with a courier.
     */
    public function canChangePickup(SellerOrder $sellerOrder): bool
    {
        if (! app(SellerOrderPickupService::class)->canChange($sellerOrder)) {
            return false;
        }

        $shipment = app(ShipmentLookupInterface::class)->getShipmentForSellerOrder($sellerOrder->id);

        return $shipment === null || $shipment->status === 'cancelled';
    }

    public function openPickupEdit(string $sellerOrderId): void
    {
        Gate::authorize(AdminPermissions::ORDERS_MANAGE);

        $sellerOrder = $this->order->sellerOrders()->findOrFail($sellerOrderId);
        $pickup = $sellerOrder->sellerSnapshot()->pickup;

        $this->pickupEditSellerOrderId = $sellerOrder->id;
        $this->pickupForm = [
            'line1' => $pickup->line1,
            'line2' => (string) $pickup->line2,
            'city' => $pickup->city,
            'state' => $pickup->state,
            'postal_code' => $pickup->postalCode,
        ];
        $this->pickupReason = '';
        $this->resetErrorBag();
    }

    public function savePickup(SellerOrderPickupService $pickups): void
    {
        Gate::authorize(AdminPermissions::ORDERS_MANAGE);

        $this->validate([
            'pickupForm.line1' => ['required', 'string', 'max:255'],
            'pickupForm.line2' => ['nullable', 'string', 'max:255'],
            'pickupForm.city' => ['required', 'string', 'max:100'],
            'pickupForm.state' => ['required', 'string', 'max:100'],
            'pickupForm.postal_code' => ['required', 'regex:/^[1-9][0-9]{5}$/'],
            'pickupReason' => ['required', 'string', 'min:5', 'max:300'],
        ], ['pickupForm.postal_code.regex' => 'Enter a 6-digit PIN code.'], ['pickupReason' => 'reason']);

        $sellerOrder = $this->order->sellerOrders()->findOrFail($this->pickupEditSellerOrderId);
        if (! $this->canChangePickup($sellerOrder)) {
            $this->addError('pickupForm.line1', 'This package is already with a courier, so its pickup address can no longer change.');

            return;
        }

        try {
            $pickups->change($sellerOrder, new SellerPickupSnapshot(
                line1: trim($this->pickupForm['line1']),
                line2: trim($this->pickupForm['line2']) ?: null,
                city: trim($this->pickupForm['city']),
                state: trim($this->pickupForm['state']),
                postalCode: trim($this->pickupForm['postal_code']),
            ), trim($this->pickupReason));
        } catch (\DomainException $e) {
            $this->addError('pickupForm.state', $e->getMessage());

            return;
        }

        $this->pickupEditSellerOrderId = null;
        $this->order->refresh();
        session()->flash('order_success', 'Pickup address changed for this package. The invoice keeps the original seller details.');
    }

    // --- Admin order actions (docs/prompts/order-admin-actions.md) ---

    /** cancel | test | archive | restore, or null when the panel is closed */
    public ?string $action = null;

    public string $actionReason = '';

    public string $refundChoice = AdminOrderActions::REFUND_GATEWAY;

    public function openAction(string $action): void
    {
        Gate::authorize(AdminPermissions::ORDERS_MANAGE);
        abort_unless(in_array($action, ['cancel', 'test', 'archive', 'restore'], true), 404);
        $this->action = $action;
        $this->deleting = false;
        $this->actionReason = '';
        $this->refundChoice = AdminOrderActions::REFUND_GATEWAY;
        $this->resetErrorBag();
    }

    public function closeAction(): void
    {
        $this->action = null;
    }

    public function runAction(AdminOrderActions $actions): void
    {
        Gate::authorize(AdminPermissions::ORDERS_MANAGE);
        $action = $this->action;
        if ($action === null) {
            return;
        }
        if ($action !== 'restore') {
            $this->validate(['actionReason' => ['required', 'string', 'min:3', 'max:500']], ['actionReason.required' => 'Give a short reason.']);
        }

        /** @var Admin $admin */
        $admin = auth('admin')->user();
        $order = Order::includingHiddenOrders()->findOrFail($this->order->id);

        try {
            $warnings = [];
            if ($action === 'cancel') {
                $warnings = $actions->cancel($order, $admin, $this->actionReason, $this->refundChoice);
            } elseif ($action === 'test') {
                $warnings = $actions->markAsTest($order, $admin, $this->actionReason);
            } elseif ($action === 'archive') {
                $actions->archive($order, $admin, $this->actionReason);
            } else {
                $actions->restore($order, $admin);
            }
        } catch (\DomainException $e) {
            session()->flash('order_error', $e->getMessage());

            return;
        }

        if ($action === 'cancel') {
            AdminActivityLogger::log('order.cancelled_by_admin', null, ['order_number' => $order->order_number, 'reason' => $this->actionReason, 'refund' => $this->refundChoice], $admin);
        }

        $this->action = null;
        session()->flash('order_success', match ($action) {
            'cancel' => 'Order cancelled.',
            'test' => 'Marked as a test order: cancelled and hidden from customers, sellers and reports.',
            'archive' => 'Archived: hidden from customers, sellers and reports.',
            default => 'Restored.',
        });
        if ($warnings !== []) {
            session()->flash('order_warnings', $warnings);
        }
        $this->mount($order->id);
    }

    // --- Permanent delete (super admin, O2) ---

    public bool $deleting = false;

    public string $deleteConfirm = '';

    public string $deleteReason = '';

    public function openDelete(): void
    {
        $this->authorizeDelete();
        $this->action = null;
        $this->deleting = true;
        $this->deleteConfirm = '';
        $this->deleteReason = '';
        $this->resetErrorBag();
    }

    public function closeDelete(): void
    {
        $this->deleting = false;
    }

    public function deleteOrder(\App\Services\AdminOrderDeletion $deletion): mixed
    {
        $admin = $this->authorizeDelete();
        $this->validate([
            'deleteConfirm' => ['required', 'string', 'max:64'],
            'deleteReason' => ['required', 'string', 'min:3', 'max:500'],
        ], ['deleteConfirm.required' => 'Type the order number.', 'deleteReason.required' => 'Give a short reason.']);

        $order = Order::includingHiddenOrders()->findOrFail($this->order->id);
        try {
            $deletion->delete($order, $admin, $this->deleteConfirm, $this->deleteReason);
        } catch (\DomainException $e) {
            $this->addError('deleteConfirm', $e->getMessage());

            return null;
        }

        session()->flash('success', 'Order '.$order->order_number.' was deleted permanently. Its details are kept in the deletion log.');

        return $this->redirectRoute('admin.orders.index', navigate: true);
    }

    public function deleteBlocker(): ?string
    {
        return app(\App\Services\AdminOrderDeletion::class)->blocker($this->order);
    }

    private function authorizeDelete(): Admin
    {
        Gate::authorize(AdminPermissions::ORDERS_MANAGE);
        /** @var Admin $admin */
        $admin = auth('admin')->user();
        abort_unless($admin->isSuperAdmin(), 403, 'Only a super admin can delete an order.');

        return $admin;
    }

    /**
     * Whether the order counts as a real sale (paid, invoiced or delivered), for the warning before hiding it.
     */
    public function isRealSale(): bool
    {
        return $this->order->payment_status === \App\Orders\Enums\PaymentStatus::Completed
            || $this->order->sellerOrders->contains(fn ($so) => filled($so->invoice_number) || in_array($so->status, [SellerOrderStatus::Delivered, SellerOrderStatus::PartiallyDelivered], true));
    }

    public function markDelivered(string $sellerOrderId, OrderService $orderService): void
    {
        Gate::authorize(AdminPermissions::ORDERS_MANAGE);

        $sellerOrder = SellerOrder::find($sellerOrderId);
        if (! $sellerOrder) {
            return;
        }

        try {
            $orderService->transitionSellerOrderStatus(
                $sellerOrder,
                SellerOrderStatus::Delivered,
                'admin',
                auth('admin')->id(),
                'Package marked as Delivered by admin'
            );

            AdminActivityLogger::log(
                'orders.deliver',
                $sellerOrder,
                [
                    'order_id' => $this->order->id,
                    'order_number' => $this->order->order_number,
                    'seller_order_id' => $sellerOrder->id,
                    'seller_profile_id' => $sellerOrder->seller_profile_id,
                ]
            );

            session()->flash('order_success', "Package for {$sellerOrder->seller_store_name} marked as Delivered.");
            $this->mount($this->order);
        } catch (\DomainException $e) {
            session()->flash('order_error', $e->getMessage());
        }
    }
}; ?>

<div class="space-y-6">
    <div class="flex items-center gap-2">
        <a href="{{ route('admin.orders.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-xs font-semibold text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white transition">
            <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
            </svg>
            <span>Back to Orders</span>
        </a>
    </div>

    <!-- Alerts -->
    @if (session()->has('order_error'))
        <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-xs font-semibold text-red-800 dark:border-red-900/50 dark:bg-red-950/50 dark:text-red-300">
            {{ session('order_error') }}
        </div>
    @endif
    @if (session()->has('order_warnings'))
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs font-semibold text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/50 dark:text-amber-200" data-test="order-warnings">
            @foreach (session('order_warnings') as $warning)
                <p>{{ $warning }}</p>
            @endforeach
        </div>
    @endif
    @if (session()->has('order_success'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-xs font-semibold text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/50 dark:text-emerald-300">
            {{ session('order_success') }}
        </div>
    @endif

    {{-- Confirm an admin action (cancel, test, archive, restore) --}}
    @if ($action)
        @php
            $paidOnline = $order->payment_method === \App\Orders\Enums\PaymentMethod::Online && $order->payment_status === \App\Orders\Enums\PaymentStatus::Completed;
            $shipped = $order->sellerOrders->contains(fn ($so) => in_array($so->status, [SellerOrderStatus::Shipped, SellerOrderStatus::Delivered, SellerOrderStatus::PartiallyDelivered], true));
        @endphp
        <div class="rounded-2xl border-2 border-amber-300 bg-white p-5 shadow-sm dark:border-amber-800 dark:bg-zinc-900" data-test="action-panel">
            <h2 class="text-base font-bold text-zinc-900 dark:text-white">
                {{ ['cancel' => 'Cancel this order', 'test' => 'Mark as a test order', 'archive' => 'Archive this order', 'restore' => 'Restore this order'][$action] }}
            </h2>
            <ul class="mt-2 list-disc space-y-1 pl-5 text-xs text-zinc-600 dark:text-zinc-300">
                @if ($action === 'cancel')
                    <li>Every open package is cancelled, stock goes back and any coupon is released. Booked courier pickups are cancelled.</li>
                @elseif ($action === 'test')
                    <li>The order is cancelled (no refund, no emails) and hidden from customers, sellers and every report. Admin finds it under Orders → Test.</li>
                @elseif ($action === 'archive')
                    <li>The order is hidden from customers, sellers and every report and export. Admin finds it under Orders → Archived. Nothing else changes.</li>
                @else
                    <li>The order shows again for the customer and seller and in reports. A cancelled order stays cancelled.</li>
                @endif
                @if (in_array($action, ['cancel', 'test'], true) && $shipped)
                    <li class="font-semibold text-red-700 dark:text-red-300">The parcel has left the seller. Arrange its return with the courier.</li>
                @endif
                @if (in_array($action, ['test', 'archive'], true) && $this->isRealSale())
                    <li class="font-semibold text-red-700 dark:text-red-300">This order will no longer appear in your GST, TCS and sales reports, and its seller is not paid for it. Keep your own record of it for GST (about 6 years).</li>
                @endif
            </ul>

            @if ($action === 'cancel' && $paidOnline)
                <fieldset class="mt-4 space-y-2" data-test="refund-choice">
                    <legend class="text-xs font-bold text-zinc-800 dark:text-zinc-200">The customer paid ₹{{ number_format($order->grand_total / 100) }} online. How is it refunded?</legend>
                    @foreach ([
                        \App\Services\AdminOrderActions::REFUND_GATEWAY => 'Refund through the payment gateway (usual)',
                        \App\Services\AdminOrderActions::REFUND_OUTSIDE => 'Already refunded outside the site',
                        \App\Services\AdminOrderActions::REFUND_NONE => 'No refund (test payment)',
                    ] as $value => $label)
                        <label class="flex items-center gap-2 text-xs text-zinc-700 dark:text-zinc-300"><input type="radio" wire:model="refundChoice" value="{{ $value }}"> {{ $label }}</label>
                    @endforeach
                </fieldset>
            @endif

            @if ($action !== 'restore')
                <div class="mt-4">
                    <label for="action-reason" class="text-xs font-bold text-zinc-800 dark:text-zinc-200">Reason</label>
                    <input id="action-reason" type="text" wire:model="actionReason" maxlength="500" placeholder="{{ $action === 'test' ? 'e.g. Test order placed by our team' : 'e.g. Customer asked to cancel by phone' }}"
                           class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                    @error('actionReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            @endif

            <div class="mt-4 flex gap-2">
                <button type="button" wire:click="runAction" wire:loading.attr="disabled" data-test="confirm-action" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-bold text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900">
                    {{ ['cancel' => 'Cancel order', 'test' => 'Mark as test', 'archive' => 'Archive', 'restore' => 'Restore'][$action] }}
                </button>
                <button type="button" wire:click="closeAction" class="rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 dark:border-zinc-700 dark:text-zinc-200">Back</button>
            </div>
        </div>
    @endif

    {{-- Permanent delete (super admin) --}}
    @if ($deleting)
        @php
            $blocker = $this->deleteBlocker();
        @endphp
        <div class="rounded-2xl border-2 border-red-400 bg-white p-5 shadow-sm dark:border-red-800 dark:bg-zinc-900" data-test="delete-panel">
            <h2 class="text-base font-bold text-red-700 dark:text-red-300">Delete this order permanently</h2>
            <ul class="mt-2 list-disc space-y-1 pl-5 text-xs text-zinc-600 dark:text-zinc-300">
                <li>The order and everything that only exists for it are removed: packages, items, history, shipments and labels, invoices and credit notes, settlement rows, refunds, returns and their photos, payment records and coupon use.</li>
                <li>Packages that haven't shipped are cancelled first, so their stock and any coupon go back. No refund is made and no emails are sent.</li>
                <li>Support cases, reviews and visitor insights stay and show "Order not available". The deletion log keeps the order number, customer, sellers, invoice numbers, totals and payment.</li>
                @if ($this->isRealSale())
                    <li class="font-semibold text-red-700 dark:text-red-300">This looks like a real sale (paid, invoiced or delivered). It will disappear from your GST, TCS and sales reports. Keep your own record of it for GST (about 6 years).</li>
                @endif
                <li class="font-semibold text-red-700 dark:text-red-300">This cannot be undone.</li>
            </ul>

            @if ($blocker)
                <p class="mt-4 rounded-lg bg-red-50 p-3 text-xs font-semibold text-red-800 dark:bg-red-950/50 dark:text-red-300" data-test="delete-blocker">{{ $blocker }}</p>
                <div class="mt-4"><button type="button" wire:click="closeDelete" class="rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 dark:border-zinc-700 dark:text-zinc-200">Back</button></div>
            @else
                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <div>
                        <label for="delete-confirm" class="text-xs font-bold text-zinc-800 dark:text-zinc-200">Type the order number <span class="font-mono">{{ $order->order_number }}</span></label>
                        <input id="delete-confirm" type="text" wire:model="deleteConfirm" autocomplete="off" class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 font-mono text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('deleteConfirm') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="delete-reason" class="text-xs font-bold text-zinc-800 dark:text-zinc-200">Reason</label>
                        <input id="delete-reason" type="text" wire:model="deleteReason" maxlength="500" placeholder="e.g. Test order from before launch" class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('deleteReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div class="mt-4 flex gap-2">
                    <button type="button" wire:click="deleteOrder" wire:loading.attr="disabled" data-test="confirm-delete" class="rounded-lg bg-red-600 px-4 py-2 text-xs font-bold text-white hover:bg-red-700">Delete permanently</button>
                    <button type="button" wire:click="closeDelete" class="rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 dark:border-zinc-700 dark:text-zinc-200">Back</button>
                </div>
            @endif
        </div>
    @endif

    <!-- Header Card -->
    <div class="flex flex-col gap-4 rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <div class="flex items-center gap-3">
                <h1 class="text-xl font-bold tracking-tight text-zinc-900 dark:text-white sm:text-2xl" data-test="order-number-heading">
                    Order {{ $order->order_number }}
                </h1>
                <span class="inline-flex items-center rounded-md px-2.5 py-1 text-xs font-bold uppercase {{ $order->status->value === 'cancelled' ? 'bg-red-50 text-red-700 dark:bg-red-950/50 dark:text-red-300' : ($order->status->value === 'completed' ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300' : 'bg-amber-50 text-amber-800 dark:bg-amber-950/50 dark:text-amber-200') }}">
                    {{ $order->status->label() }}
                </span>
                @if ($order->admin_state)
                    <span class="inline-flex items-center rounded-md bg-zinc-900 px-2.5 py-1 text-xs font-bold uppercase text-white dark:bg-white dark:text-zinc-900" data-test="admin-state-badge">{{ $order->admin_state === 'test' ? 'Test order' : 'Archived' }}</span>
                @endif
            </div>
            @if ($order->admin_state)
                <p class="mt-1 text-xs font-semibold text-zinc-600 dark:text-zinc-300">Hidden from customers, sellers and reports{{ $order->admin_state_reason ? ': '.$order->admin_state_reason : '' }}{{ $order->admin_state_at ? ' ('.format_datetime($order->admin_state_at).')' : '' }}</p>
            @endif
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                Placed on @datetime($order->placed_at) • Payment: {{ $order->payment_method->label() }} ({{ $order->paymentLabel() }})
            </p>
        </div>

        <div class="text-right">
            <span class="text-xs uppercase font-semibold text-zinc-400">Total Order Value</span>
            <div class="text-2xl font-black text-zinc-900 dark:text-white" data-test="order-grand-total">
                ₹{{ number_format($order->grand_total / 100) }}
            </div>
            @can('orders.manage')
                <div class="mt-3 flex flex-wrap justify-end gap-2" data-test="order-actions">
                    @if ($order->admin_state)
                        <button type="button" wire:click="openAction('restore')" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200">Restore</button>
                    @else
                        @if ($order->status->value !== 'cancelled')
                            <button type="button" wire:click="openAction('cancel')" data-test="action-cancel" class="rounded-lg border border-red-300 bg-red-50 px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-100 dark:border-red-900/50 dark:bg-red-950/40 dark:text-red-300">Cancel order</button>
                        @endif
                        <button type="button" wire:click="openAction('test')" data-test="action-test" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200">Mark as test</button>
                        <button type="button" wire:click="openAction('archive')" data-test="action-archive" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200">Archive</button>
                    @endif
                    @if (auth('admin')->user()?->isSuperAdmin())
                        <button type="button" wire:click="openDelete" data-test="action-delete" class="rounded-lg border border-red-300 px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50 dark:border-red-900/50 dark:text-red-300">Delete…</button>
                    @endif
                </div>
            @endcan
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Main: Seller Packages / Orders -->
        <div class="lg:col-span-2 space-y-6">
            <h2 class="text-sm font-bold uppercase tracking-wider text-zinc-600 dark:text-zinc-300">
                Fulfillment Packages ({{ $order->sellerOrders->count() }})
            </h2>

            @if ($overrideSellerOrderId)
                @php
                    $overridePackage = $order->sellerOrders->firstWhere('id', $overrideSellerOrderId);
                    $overrideLines = app(ReturnRequestServiceInterface::class)->returnableLines($overrideSellerOrderId);
                @endphp
                <form wire:submit.prevent="createOverrideReturn" data-test="override-return-form" class="rounded-2xl border border-amber-300 bg-amber-50 p-5 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200 space-y-3">
                    <h3 class="text-sm font-bold">Create a return for {{ $overridePackage?->seller_store_name }} (admin override)</h3>
                    <p>Use this when the customer cannot request it themselves, e.g. after the return window. The reason is required and logged.</p>
                    @foreach ($overrideLines as $itemId => $line)
                        @if ($line['available'] > 0)
                            <label class="flex items-center justify-between gap-2">
                                <span>{{ $line['title'] }} @if ($line['deadline']) (window {{ now()->greaterThan($line['deadline']) ? 'closed' : 'open until' }} @datetime($line['deadline'])) @endif</span>
                                <select wire:model="overrideUnits.{{ $itemId }}" class="rounded-lg border border-amber-300 bg-white p-1.5 dark:bg-zinc-900">
                                    @for ($n = 0; $n <= $line['available']; $n++)
                                        <option value="{{ $n }}">{{ $n }}</option>
                                    @endfor
                                </select>
                            </label>
                        @endif
                    @endforeach
                    <select wire:model="overrideReturnReason" class="w-full rounded-lg border border-amber-300 bg-white p-2 dark:bg-zinc-900">
                        <option value="">Return reason</option>
                        @foreach (ReturnReason::cases() as $reason)
                            <option value="{{ $reason->value }}">{{ $reason->label() }}</option>
                        @endforeach
                    </select>
                    <div class="flex gap-4">
                        <label><input type="radio" wire:model="overridePreference" value="refund" /> Refund</label>
                        <label><input type="radio" wire:model="overridePreference" value="replacement" /> Replacement</label>
                    </div>
                    <input type="file" wire:model="overridePhotos" multiple accept="image/jpeg,image/png,image/webp" class="block w-full" />
                    <input wire:model="overrideNote" type="text" placeholder="Why is this allowed? (required, logged)" data-test="override-note" class="w-full rounded-lg border border-amber-300 bg-white p-2 dark:bg-zinc-900" />
                    @error('override') <p data-test="override-error" class="font-semibold text-red-600">{{ $message }}</p> @enderror
                    <div class="flex gap-2">
                        <button type="submit" wire:confirm="Create this return on the customer's behalf?" data-test="create-override-return-btn" class="rounded-lg bg-amber-500 px-4 py-2 font-bold text-zinc-900">Create return</button>
                        <button type="button" wire:click="$set('overrideSellerOrderId', null)" class="rounded-lg border border-amber-400 px-4 py-2">Cancel</button>
                    </div>
                </form>
            @endif

            @foreach ($order->sellerOrders as $sellerOrder)
                <div class="rounded-2xl border border-zinc-200 bg-white shadow-xs dark:border-zinc-800 dark:bg-zinc-900 overflow-hidden" data-test="seller-package-card">
                    <div class="border-b border-zinc-100 bg-zinc-50/70 p-4 dark:border-zinc-800 dark:bg-zinc-800/40 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <div class="text-xs font-bold text-zinc-900 dark:text-white flex items-center gap-1.5">
                                <span>Seller:</span>
                                @if ($sellerOrder->sellerProfile?->isAnonymized())
                                    <span class="text-zinc-500 italic" data-test="seller-anonymized">Deleted seller</span>
                                @elseif ($this->canViewSellers() && $sellerOrder->seller_profile_id)
                                    <a href="{{ route('admin.sellers.show', $sellerOrder->seller_profile_id) }}" wire:navigate class="text-emerald-600 hover:text-emerald-700 dark:text-emerald-400 hover:underline" data-test="seller-store-link">
                                        {{ $sellerOrder->seller_store_name }}
                                    </a>
                                @else
                                    <span data-test="seller-store-name">{{ $sellerOrder->seller_store_name }}</span>
                                @endif
                            </div>
                            @php $sellerAtOrder = $sellerOrder->sellerSnapshot(); @endphp
                            <div class="text-[11px] text-zinc-500 dark:text-zinc-400">
                                GSTIN: {{ $sellerAtOrder->gstin ?? 'N/A' }} • State: {{ $sellerAtOrder->pickup->state ?: 'N/A' }}
                            </div>
                            <details class="mt-1 text-[11px] text-zinc-500 dark:text-zinc-400" data-test="seller-at-order">
                                <summary class="cursor-pointer font-semibold text-zinc-600 dark:text-zinc-300">Seller details on this order</summary>
                                <dl class="mt-1 space-y-0.5">
                                    <div>Legal name: <span class="text-zinc-800 dark:text-zinc-200">{{ $sellerAtOrder->legalName ?: '—' }}</span></div>
                                    <div>Business type: <span class="text-zinc-800 dark:text-zinc-200">{{ $sellerAtOrder->businessType ?: '—' }}</span></div>
                                    <div>Email: <span class="text-zinc-800 dark:text-zinc-200">{{ $sellerAtOrder->email ?: '—' }}</span> • Phone: <span class="text-zinc-800 dark:text-zinc-200">{{ $sellerAtOrder->phone ?: '—' }}</span></div>
                                    <div>Pickup: <span class="text-zinc-800 dark:text-zinc-200" data-test="seller-at-order-pickup">{{ $sellerAtOrder->pickup->oneLine() ?: '—' }}</span></div>
                                    <div>{{ $sellerAtOrder->takenAt ? 'Copied when ordered, '.$sellerAtOrder->takenAt->timezone(config('app.timezone'))->format('j M Y, g:i a') : 'Placed before seller details were copied onto orders: shown from the seller\'s profile' }}</div>
                                </dl>
                                @if ($this->canChangePickup($sellerOrder) && auth('admin')->user()?->can('orders.manage'))
                                    <button type="button" wire:click="openPickupEdit('{{ $sellerOrder->id }}')" data-test="change-pickup-btn" class="mt-1 font-semibold text-emerald-700 hover:underline dark:text-emerald-400">Change pickup address for this package</button>
                                @endif
                            </details>
                            @if ($pickupEditSellerOrderId === $sellerOrder->id)
                                <form wire:submit="savePickup" class="mt-2 space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs dark:border-amber-900/50 dark:bg-amber-950/30" data-test="pickup-form">
                                    <p class="text-amber-900 dark:text-amber-200">The courier will collect this package from this address. It must be in the same state; the invoice keeps the original seller details.</p>
                                    <input wire:model="pickupForm.line1" type="text" placeholder="Address line 1" aria-label="Address line 1" class="block w-full rounded border border-zinc-300 bg-white px-2 py-1 dark:border-zinc-700 dark:bg-zinc-900" />
                                    <input wire:model="pickupForm.line2" type="text" placeholder="Address line 2 (optional)" aria-label="Address line 2" class="block w-full rounded border border-zinc-300 bg-white px-2 py-1 dark:border-zinc-700 dark:bg-zinc-900" />
                                    <div class="grid grid-cols-3 gap-2">
                                        <input wire:model="pickupForm.city" type="text" placeholder="City" aria-label="City" class="rounded border border-zinc-300 bg-white px-2 py-1 dark:border-zinc-700 dark:bg-zinc-900" />
                                        <input wire:model="pickupForm.state" type="text" placeholder="State" aria-label="State" class="rounded border border-zinc-300 bg-white px-2 py-1 dark:border-zinc-700 dark:bg-zinc-900" />
                                        <input wire:model="pickupForm.postal_code" type="text" placeholder="PIN code" aria-label="PIN code" class="rounded border border-zinc-300 bg-white px-2 py-1 dark:border-zinc-700 dark:bg-zinc-900" />
                                    </div>
                                    <input wire:model="pickupReason" type="text" placeholder="Reason (kept in the activity log)" aria-label="Reason" class="block w-full rounded border border-zinc-300 bg-white px-2 py-1 dark:border-zinc-700 dark:bg-zinc-900" />
                                    @foreach (['pickupForm.line1', 'pickupForm.city', 'pickupForm.state', 'pickupForm.postal_code', 'pickupReason'] as $field)
                                        @error($field) <p class="text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                                    @endforeach
                                    <div class="flex gap-2">
                                        <button type="submit" class="rounded bg-zinc-900 px-3 py-1 font-semibold text-white dark:bg-white dark:text-zinc-900">Save pickup address</button>
                                        <button type="button" wire:click="$set('pickupEditSellerOrderId', null)" class="rounded border border-zinc-300 px-3 py-1 font-semibold dark:border-zinc-700">Cancel</button>
                                    </div>
                                </form>
                            @endif
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            @if ($sellerOrder->courier_name || $sellerOrder->tracking_number)
                                <div class="text-[11px] text-zinc-500 mr-2">
                                    {{ $sellerOrder->courier_name }}: <span class="font-mono font-bold text-zinc-700 dark:text-zinc-300">{{ $sellerOrder->tracking_number }}</span>
                                </div>
                            @endif
                            @can(AdminPermissions::RETURNS_VIEW)
                                @if (\App\Returns\Models\ReturnRequest::where('seller_order_id', $sellerOrder->id)->exists())
                                    <a href="{{ route('admin.returns.index', ['sellerOrder' => $sellerOrder->id, 'status' => 'all']) }}" wire:navigate data-test="order-returns-link" class="text-[11px] font-bold text-indigo-600 underline dark:text-indigo-400">Returns</a>
                                @endif
                            @endcan
                            @can(AdminPermissions::RETURNS_MANAGE)
                                @if (in_array($sellerOrder->status->value, ['delivered', 'partially_delivered', 'partially_refunded'], true))
                                    <button type="button" wire:click="openOverrideReturn('{{ $sellerOrder->id }}')" data-test="open-override-return-btn" class="text-[11px] font-bold text-zinc-600 underline dark:text-zinc-300">Create return</button>
                                @endif
                            @endcan
                            <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-bold uppercase {{ $sellerOrder->status->value === 'cancelled' ? 'bg-red-50 text-red-700 dark:bg-red-950/50 dark:text-red-300' : ($sellerOrder->status->value === 'delivered' ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300' : 'bg-blue-50 text-blue-700 dark:bg-blue-950/50 dark:text-blue-300') }}">
                                {{ $sellerOrder->status->label() }}
                            </span>
                            @can(AdminPermissions::ORDERS_MANAGE)
                                @if ($sellerOrder->status->canDeliver())
                                    <button
                                        type="button"
                                        wire:click="markDelivered('{{ $sellerOrder->id }}')"
                                        class="rounded-lg bg-emerald-600 px-3 py-1 text-xs font-bold uppercase tracking-wider text-white shadow-xs hover:bg-emerald-700 transition"
                                        data-test="mark-delivered-button"
                                    >
                                        Mark Delivered
                                    </button>
                                @endif
                            @endcan
                        </div>
                    </div>

                    <!-- Items Table -->
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="border-b border-zinc-100 text-zinc-400 font-bold dark:border-zinc-800">
                                <tr>
                                    <th class="py-2.5 px-4">Item Details</th>
                                    <th class="py-2.5 px-3">HSN</th>
                                    <th class="py-2.5 px-3">GST Rate</th>
                                    <th class="py-2.5 px-3">MRP</th>
                                    <th class="py-2.5 px-3">Unit Price</th>
                                    <th class="py-2.5 px-3">Qty</th>
                                    <th class="py-2.5 px-4 text-right">Line Total</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                @foreach ($sellerOrder->items as $item)
                                    <tr>
                                        <td class="py-3 px-4">
                                            <div class="flex items-center gap-3">
                                                @if ($item->imageUrl())
                                                    <img src="{{ $item->imageUrl() }}" alt="" class="size-10 rounded-lg object-cover border border-zinc-200 dark:border-zinc-700" />
                                                @else
                                                    <div class="size-10 rounded-lg bg-zinc-100 dark:bg-zinc-800 flex items-center justify-center text-zinc-400">
                                                        <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                                        </svg>
                                                    </div>
                                                @endif
                                                <div>
                                                    <div class="font-bold text-zinc-900 dark:text-white">{{ $item->title }}</div>
                                                    @if ($item->variant_title)
                                                        <div class="text-[11px] text-zinc-500">{{ $item->variant_title }}</div>
                                                    @endif
                                                    <div class="text-[10px] text-zinc-400">SKU: {{ $item->sku }} • UPID: {{ $item->upid }}</div>
                                                    <x-personalisation-details :personalisation="$item->personalisation" compact class="mt-1" />
                                                    @if ($item->declaration)
                                                        <details class="mt-1 text-[11px] text-zinc-500 dark:text-zinc-400" data-test="order-item-declaration">
                                                            <summary class="cursor-pointer font-semibold">Declared when ordered</summary>
                                                            <dl class="mt-1 space-y-0.5">
                                                                @foreach (['generic_name' => 'Generic name', 'net_quantity' => 'Net quantity', 'country_of_origin' => 'Country of origin', 'manufacturer_name' => 'Manufacturer', 'manufacturer_address' => 'Manufacturer address', 'packer_name' => 'Packer', 'packer_address' => 'Packer address', 'importer_name' => 'Importer', 'importer_address' => 'Importer address', 'consumer_care' => 'Consumer care', 'bis_licence' => 'BIS licence'] as $key => $label)
                                                                    @if (filled($item->declaration[$key] ?? null))
                                                                        <div><dt class="inline">{{ $label }}:</dt> <dd class="inline text-zinc-800 dark:text-zinc-200">{{ $key === 'country_of_origin' ? (\App\Catalog\Support\Countries::name($item->declaration[$key]) ?? $item->declaration[$key]) : $item->declaration[$key] }}</dd></div>
                                                                    @endif
                                                                @endforeach
                                                                @if (blank($item->declaration['declared_at'] ?? null))
                                                                    <div class="font-medium text-amber-700 dark:text-amber-400">The seller had not declared this product when it was ordered.</div>
                                                                @endif
                                                            </dl>
                                                        </details>
                                                    @endif
                                                </div>
                                            </div>
                                        </td>
                                        <td class="py-3 px-3 text-zinc-600 dark:text-zinc-400">{{ $item->hsn_code ?? '—' }}</td>
                                        <td class="py-3 px-3 text-zinc-600 dark:text-zinc-400">
                                            {{ $item->gst_rate }}%
                                            <div class="text-[10px] text-zinc-400">(₹{{ number_format($item->gst_amount / 100, 2) }})</div>
                                        </td>
                                        <td class="py-3 px-3 text-zinc-500 dark:text-zinc-400 line-through">₹{{ number_format($item->mrp / 100) }}</td>
                                        <td class="py-3 px-3 font-semibold text-zinc-900 dark:text-white">₹{{ number_format($item->unit_price / 100) }}</td>
                                        <td class="py-3 px-3 text-zinc-700 dark:text-zinc-300 font-bold">{{ $item->qty }}</td>
                                        <td class="py-3 px-4 text-right font-bold text-zinc-900 dark:text-white">₹{{ number_format($item->line_total / 100) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <!-- Package Totals Summary -->
                    @php
                        $packageMrp = $sellerOrder->items->sum(fn ($i) => $i->mrp * $i->qty);
                        $packageGst = $sellerOrder->items->sum('gst_amount');
                    @endphp
                    <div class="border-t border-zinc-100 bg-zinc-50/50 p-4 dark:border-zinc-800 dark:bg-zinc-800/20">
                        <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 text-xs">
                            <div>
                                <span class="text-zinc-400 block text-[11px]">MRP Total</span>
                                <span class="font-bold text-zinc-700 dark:text-zinc-300">₹{{ number_format($packageMrp / 100) }}</span>
                            </div>
                            <div>
                                <span class="text-zinc-400 block text-[11px]">Discount Total</span>
                                <span class="font-bold text-emerald-600 dark:text-emerald-400">−₹{{ number_format($sellerOrder->discount_total / 100) }}</span>
                            </div>
                            <div>
                                <span class="text-zinc-400 block text-[11px]">GST Total</span>
                                <span class="font-bold text-zinc-700 dark:text-zinc-300">₹{{ number_format($packageGst / 100, 2) }}</span>
                            </div>
                            <div>
                                <span class="text-zinc-400 block text-[11px]">Package Total</span>
                                <span class="font-bold text-zinc-900 dark:text-white">₹{{ number_format($sellerOrder->customerTotalPaise() / 100) }}</span>
                                @if ($sellerOrder->delivery_fee > 0)
                                    <span class="block text-[11px] text-zinc-400" data-test="package-delivery">incl. ₹{{ number_format($sellerOrder->delivery_fee / 100) }} delivery</span>
                                @endif
                            </div>
                            <div>
                                @if ($order->payment_method === \App\Orders\Enums\PaymentMethod::CashOnDelivery)
                                    <span class="text-zinc-400 block text-[11px]">COD to Collect</span>
                                    <span class="font-bold text-zinc-900 dark:text-white" data-test="package-collect">₹{{ number_format(($sellerOrder->expected_cod_amount_paise ?? $sellerOrder->customerTotalPaise()) / 100) }}</span>
                                @else
                                    <span class="text-zinc-400 block text-[11px]">To Collect</span>
                                    <span class="font-bold text-emerald-600 dark:text-emerald-400" data-test="package-collect">₹0 · Paid online</span>
                                @endif
                            </div>
                        </div>
                    </div>

                    <!-- Package Status Timeline -->
                    @if ($sellerOrder->statusHistories->isNotEmpty())
                        <div class="border-t border-zinc-100 bg-zinc-50/40 p-4 dark:border-zinc-800 dark:bg-zinc-900/50">
                            <h3 class="text-[11px] font-bold uppercase tracking-wider text-zinc-400 mb-2">Audit Trail</h3>
                            <div class="space-y-2">
                                @foreach ($sellerOrder->statusHistories->sortBy('created_at') as $history)
                                    <div class="flex items-center gap-2 text-[11px]">
                                        <span class="size-1.5 rounded-full bg-zinc-400"></span>
                                        <span class="font-semibold text-zinc-700 dark:text-zinc-300">
                                            {{ $history->from_status ? \App\Orders\Enums\SellerOrderStatus::labelFor($history->from_status).' → ' : '' }}{{ \App\Orders\Enums\SellerOrderStatus::labelFor($history->to_status) }}
                                        </span>
                                        <span class="text-zinc-400">by {{ $history->changed_by_type }}</span>
                                        @if ($history->reason)
                                            <span class="text-zinc-500 italic">({{ $history->reason }})</span>
                                        @endif
                                        <span class="ml-auto text-zinc-400">@datetime($history->created_at)</span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>

        <!-- Sidebar: Customer & Delivery Details & Per-Seller Split -->
        <div class="space-y-6">
            <!-- Customer Card -->
            <div class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-xs font-bold uppercase tracking-wider text-zinc-400">Customer Information</h2>
                    @if ($order->user_id && $this->canViewCustomers() && $order->user && ! $order->user->isAnonymized())
                        <a href="{{ route('admin.customers.show', $order->user_id) }}" wire:navigate class="text-xs font-medium text-emerald-600 hover:text-emerald-700 dark:text-emerald-400 hover:underline" data-test="view-customer-profile-link">
                            View Profile &rarr;
                        </a>
                    @endif
                </div>
                <div class="space-y-2 text-xs">
                    <div>
                        <span class="text-zinc-500 dark:text-zinc-400 block text-[11px]">Name</span>
                        @if ($order->user?->isAnonymized())
                            <span class="font-bold text-zinc-500 italic" data-test="customer-anonymized">Deleted user</span>
                        @elseif ($this->canViewCustomers() && $order->user_id && $order->user)
                            <a href="{{ route('admin.customers.show', $order->user_id) }}" wire:navigate class="font-bold text-zinc-900 hover:text-emerald-600 dark:text-white dark:hover:text-emerald-400" data-test="customer-name-link">
                                {{ $order->user->name }}
                            </a>
                        @else
                            <span class="font-bold text-zinc-900 dark:text-white" data-test="customer-name-text">{{ $order->user->name ?? 'Deleted user' }}</span>
                        @endif
                    </div>

                    <div>
                        <span class="text-zinc-500 dark:text-zinc-400 block text-[11px]">Email</span>
                        <span class="text-zinc-700 dark:text-zinc-300" data-test="customer-email-display">
                            @if ($this->canViewCustomers())
                                {{ $order->user->email ?? '—' }}
                            @else
                                {{ $this->maskEmail($order->user?->email) }}
                            @endif
                        </span>
                    </div>

                    <div>
                        <span class="text-zinc-500 dark:text-zinc-400 block text-[11px]">Phone</span>
                        <span class="text-zinc-700 dark:text-zinc-300" data-test="customer-phone-display">
                            @if ($this->canViewCustomers())
                                {{ $order->user->phone ?? '—' }}
                            @else
                                {{ $this->maskPhone($order->user?->phone) }}
                            @endif
                        </span>
                    </div>

                    <div class="pt-2 border-t border-zinc-100 dark:border-zinc-800 flex justify-between items-center text-xs">
                        <span class="text-zinc-500 dark:text-zinc-400">Lifetime Orders</span>
                        <span class="font-bold text-zinc-900 dark:text-white" data-test="customer-lifetime-orders">{{ $customerLifetimeOrdersCount }}</span>
                    </div>
                </div>
            </div>

            <!-- Delivery Address Card -->
            <div class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
                <h2 class="text-xs font-bold uppercase tracking-wider text-zinc-400 mb-3">Delivery Address Snapshot</h2>
                @php $addr = $order->delivery_address; @endphp
                <div class="space-y-1 text-xs text-zinc-700 dark:text-zinc-300" data-test="delivery-address-card">
                    <div class="font-bold text-zinc-900 dark:text-white">{{ $addr['name'] ?? '' }}</div>
                    <div>Phone: <span class="font-semibold">{{ $addr['phone'] ?? '' }}</span></div>
                    <div>{{ $addr['address_line'] ?? '' }}</div>
                    @if (!empty($addr['locality']))
                        <div>Locality: {{ $addr['locality'] }}</div>
                    @endif
                    <div>{{ $addr['city'] ?? '' }}, {{ $addr['state'] ?? '' }} - {{ $addr['pincode'] ?? '' }}</div>
                    @if (!empty($addr['landmark']))
                        <div class="text-zinc-500">Landmark: {{ $addr['landmark'] }}</div>
                    @endif
                </div>
            </div>

            <!-- Payment & Totals & Per-Seller Split -->
            <div class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-4">
                <div>
                    <h2 class="text-xs font-bold uppercase tracking-wider text-zinc-400 mb-3">Payment & Totals</h2>
                    <div class="space-y-2 text-xs">
                        <div class="flex justify-between text-zinc-600 dark:text-zinc-400">
                            <span>Items MRP</span>
                            <span>₹{{ number_format($order->items_mrp_total / 100) }}</span>
                        </div>
                        <div class="flex justify-between text-emerald-600 dark:text-emerald-400">
                            <span>Catalog Discount</span>
                            <span>−₹{{ number_format($order->discount_total / 100) }}</span>
                        </div>
                        @if (($order->coupon_discount_total ?? 0) > 0)
                            <div class="flex justify-between text-emerald-600 dark:text-emerald-400 font-medium">
                                <span>Coupon ({{ $order->coupon_code }})</span>
                                <span>−₹{{ number_format($order->coupon_discount_total / 100) }}</span>
                            </div>
                        @endif
                        <div class="flex justify-between text-zinc-600 dark:text-zinc-400">
                            <span>Delivery Fee</span>
                            <span>{{ $order->delivery_fee === 0 ? 'FREE' : '₹' . number_format($order->delivery_fee / 100) }}</span>
                        </div>
                        <div class="border-t border-zinc-100 pt-2 flex justify-between font-bold text-sm text-zinc-900 dark:text-white dark:border-zinc-800">
                            <span>Grand Total</span>
                            <span data-test="sidebar-grand-total">₹{{ number_format($order->grand_total / 100) }}</span>
                        </div>
                    </div>
                </div>

                <!-- How it was paid: online attempts and refunds back through the gateway -->
                @php
                    $paymentAttempts = \App\Payments\Models\Payment::where('order_id', $order->id)->latest()->get();
                    // Every refund on the order, pending ones included (docs/prompts/order-alerts.md)
                    $orderRefunds = \App\Orders\Models\CustomerRefund::where('order_id', $order->id)->where('status', '!=', \App\Orders\Enums\RefundStatus::NotCollected->value)->oldest()->get();
                    $canManageRefunds = (bool) auth('admin')->user()?->can(\App\Support\AdminPermissions::REFUNDS_MANAGE);
                @endphp
                <div class="border-t border-zinc-100 pt-4 dark:border-zinc-800 text-xs space-y-2" data-test="order-payments">
                    <div class="flex justify-between">
                        <span class="text-zinc-500">Payment</span>
                        <span class="font-semibold text-zinc-900 dark:text-white">{{ $order->payment_method->label() }} · {{ $order->paymentLabel() }}</span>
                    </div>
                    @foreach ($paymentAttempts as $attempt)
                        <div class="rounded-lg bg-zinc-50 p-2 dark:bg-zinc-800/50">
                            <div class="flex justify-between">
                                <span class="font-mono text-zinc-600 dark:text-zinc-300">{{ $attempt->gateway_payment_id ?? $attempt->gateway_order_id }}</span>
                                <span class="font-semibold">{{ $attempt->status->label() }}</span>
                            </div>
                            <p class="text-zinc-500">{{ ucfirst($attempt->gateway) }}{{ $attempt->method_detail ? ' · '.strtoupper($attempt->method_detail) : '' }} · ₹{{ number_format($attempt->amount_paise / 100, 2) }}{{ $attempt->mode->value === 'test' ? ' · test' : '' }}</p>
                            @if ($attempt->flag)
                                <p class="text-amber-700 dark:text-amber-400">{{ $attempt->flag_note ?? $attempt->flag }}</p>
                            @endif
                        </div>
                    @endforeach
                    @if ($orderRefunds->isNotEmpty())
                        <p class="pt-1 text-[11px] font-bold uppercase tracking-wider text-zinc-400">Refunds</p>
                    @endif
                    @foreach ($orderRefunds as $orderRefund)
                        @php
                            $refundTone = match ($orderRefund->status) {
                                \App\Orders\Enums\RefundStatus::Paid => 'border-emerald-200 bg-emerald-50 dark:border-emerald-900/50 dark:bg-emerald-950/30',
                                \App\Orders\Enums\RefundStatus::Failed => 'border-rose-200 bg-rose-50 dark:border-rose-900/50 dark:bg-rose-950/30',
                                default => 'border-amber-200 bg-amber-50 dark:border-amber-900/50 dark:bg-amber-950/30',
                            };
                            $refundRef = $orderRefund->gateway_refund_id ?: $orderRefund->utr;
                        @endphp
                        <div class="rounded-lg border p-2 space-y-0.5 {{ $refundTone }}" data-test="order-refund">
                            <div class="flex justify-between gap-2">
                                <span class="font-semibold text-zinc-900 dark:text-white">₹{{ number_format($orderRefund->amount_paise / 100, 2) }}</span>
                                <span class="font-bold" data-test="order-refund-status">{{ $orderRefund->status->label() }}</span>
                            </div>
                            @if ((int) $orderRefund->cancellation_fee_paise > 0)
                                <p class="text-amber-700 dark:text-amber-400" data-test="order-refund-fee-kept">Gateway charge kept ₹{{ number_format($orderRefund->cancellation_fee_paise / 100, 2) }} (customer cancelled after the free window)</p>
                            @endif
                            <p class="text-zinc-600 dark:text-zinc-300">To: {{ $orderRefund->payoutDestination(full: $canManageRefunds) }}</p>
                            @if ($refundRef)
                                <p class="font-mono text-zinc-600 dark:text-zinc-300">Ref {{ $refundRef }}</p>
                            @endif
                            <p class="text-zinc-500">Started @datetime($orderRefund->created_at)</p>
                            @if ($orderRefund->paid_at)
                                <p class="text-zinc-500">Refunded @datetime($orderRefund->paid_at)</p>
                            @endif
                            @if ($orderRefund->failure_reason)
                                <p class="text-rose-700 dark:text-rose-300">{{ $orderRefund->failure_reason }}</p>
                            @endif
                            @if ($orderRefund->status === \App\Orders\Enums\RefundStatus::Pending)
                                <p class="font-semibold text-amber-800 dark:text-amber-300" data-test="order-refund-todo">
                                    @if ($order->payment_method === \App\Orders\Enums\PaymentMethod::Online && ! $orderRefund->gateway_refund_id)
                                        Not refunded yet. If you refunded it in the Razorpay dashboard, record the refund ID in Refunds; otherwise pay it there by UPI or bank. Never both.
                                    @else
                                        Waiting to be paid by UPI or bank in Refunds.
                                    @endif
                                </p>
                            @endif
                        </div>
                    @endforeach
                    @if ($orderRefunds->isNotEmpty())
                        <a href="{{ route('admin.refunds.index', ['status' => 'all']) }}" wire:navigate class="inline-block font-semibold text-sky-700 hover:underline dark:text-sky-400" data-test="order-refunds-link">Open in Refunds</a>
                    @endif
                    @if ($paymentAttempts->isNotEmpty() && auth('admin')->user()?->can(\App\Support\AdminPermissions::PAYMENTS_VIEW))
                        <a href="{{ route('admin.payments.index', ['search' => $order->order_number]) }}" wire:navigate class="inline-block font-semibold text-sky-700 hover:underline dark:text-sky-400">Open in Payments</a>
                    @endif
                </div>

                <!-- Per-Seller Split -->
                <div class="border-t border-zinc-100 pt-4 dark:border-zinc-800" data-test="per-seller-split-section">
                    <h3 class="text-xs font-bold uppercase tracking-wider text-zinc-400 mb-2.5">Per-Seller Split</h3>
                    <div class="space-y-2 text-xs">
                        @foreach ($order->sellerOrders as $so)
                            @php
                                $pct = $order->grand_total > 0 ? round(($so->customerTotalPaise() / $order->grand_total) * 100, 1) : 0;
                            @endphp
                            <div class="flex items-center justify-between text-zinc-700 dark:text-zinc-300" data-test="seller-split-row">
                                <span class="truncate max-w-[140px]" title="{{ $so->seller_store_name }}">{{ $so->seller_store_name }}</span>
                                <span class="font-semibold text-zinc-900 dark:text-white flex items-center gap-1.5">
                                    <span data-test="seller-split-amount">₹{{ number_format($so->customerTotalPaise() / 100) }}</span>
                                    <span class="text-[11px] text-zinc-400 font-normal" data-test="seller-split-pct">({{ $pct }}%)</span>
                                </span>
                            </div>
                        @endforeach
                        <div class="border-t border-dashed border-zinc-200 pt-2 flex justify-between font-bold text-zinc-900 dark:text-white dark:border-zinc-800">
                            <span>Total Package Split</span>
                            <span data-test="split-grand-total">₹{{ number_format($order->sellerOrders->sum(fn ($so) => $so->customerTotalPaise()) / 100) }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
