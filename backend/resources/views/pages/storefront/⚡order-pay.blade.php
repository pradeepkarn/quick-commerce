<?php

namespace App\Livewire\Storefront;

use App\Orders\Enums\OrderStatus;
use App\Orders\Models\Order;
use App\Payments\Services\OnlinePaymentService;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.storefront', ['seo' => new \App\Support\SeoData(title: 'Pay for your order', robots: 'noindex, nofollow')])] class extends Component {
    public string $orderNumber;

    public ?string $errorMessage = null;

    public function mount(string $order, OnlinePaymentService $payments): void
    {
        $this->orderNumber = $order;

        $orderModel = $this->order;
        if (! $orderModel) {
            abort(404, 'Order not found.');
        }

        $this->authorize('view', $orderModel);

        $payments->expireIfDue($orderModel);
        $this->leaveIfNotAwaitingPayment();

        $this->errorMessage = session('payment_error');
    }

    #[Computed]
    public function order(): ?Order
    {
        return Order::with(['sellerOrders.items'])->where('order_number', $this->orderNumber)->first();
    }

    #[Computed]
    public function expiresAt(): ?Carbon
    {
        $order = $this->order;

        return $order ? app(OnlinePaymentService::class)->expiresAt($order) : null;
    }

    public function startPayment(OnlinePaymentService $payments): void
    {
        $order = $this->order;
        if (! $order) {
            return;
        }

        $this->authorize('view', $order);
        $this->errorMessage = null;

        try {
            $checkout = $payments->start($order);
        } catch (\DomainException $e) {
            unset($this->order);
            if (! $this->leaveIfNotAwaitingPayment()) {
                $this->errorMessage = $e->getMessage();
            }

            return;
        }

        $this->dispatch('payment-checkout', script: $checkout['script'], options: $checkout['options']);
    }

    /**
     * Polled while the page is open: the webhook may confirm or the deadline may pass meanwhile.
     */
    public function refreshStatus(OnlinePaymentService $payments): void
    {
        $order = $this->order;
        if ($order) {
            $payments->expireIfDue($order);
        }

        unset($this->order);
        $this->leaveIfNotAwaitingPayment();
    }

    private function leaveIfNotAwaitingPayment(): bool
    {
        $order = $this->order;
        if (! $order || $order->status === OrderStatus::PendingPayment) {
            return false;
        }

        $this->redirect($order->status === OrderStatus::Placed
            ? route('orders.success', ['order' => $order->order_number])
            : route('orders.show', ['order' => $order->order_number]));

        return true;
    }
}; ?>

<div class="mx-auto max-w-2xl px-4 py-10 sm:px-6 lg:px-8" wire:poll.15s="refreshStatus">
    @php
        $order = $this->order;
        $expiresAt = $this->expiresAt;
    @endphp

    @if ($order)
        <div class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900"
             x-data="{
                 failure: null,
                 loadScript(src) {
                     return new Promise((resolve, reject) => {
                         if (window.Razorpay) { resolve(); return; }
                         const tag = document.createElement('script');
                         tag.src = src;
                         tag.onload = resolve;
                         tag.onerror = () => reject(new Error('script'));
                         document.head.appendChild(tag);
                     });
                 },
                 async open(detail) {
                     this.failure = null;
                     try {
                         await this.loadScript(detail.script);
                     } catch (e) {
                         this.failure = 'The payment window could not load. Check your connection and try again.';
                         return;
                     }
                     const form = this.$refs.returnForm;
                     const checkout = new window.Razorpay(Object.assign({}, detail.options, {
                         handler: (response) => {
                             form.querySelector('[name=razorpay_payment_id]').value = response.razorpay_payment_id;
                             form.querySelector('[name=razorpay_order_id]').value = response.razorpay_order_id;
                             form.querySelector('[name=razorpay_signature]').value = response.razorpay_signature;
                             form.submit();
                         },
                     }));
                     checkout.on('payment.failed', (response) => {
                         this.failure = (response.error && response.error.description) || 'The payment did not go through. You can try again.';
                     });
                     checkout.open();
                 },
             }"
             x-on:payment-checkout.window="open($event.detail)">

            <h1 class="text-xl font-extrabold tracking-tight text-zinc-900 dark:text-white">Complete your payment</h1>
            <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
                Order <strong class="text-zinc-900 dark:text-white">{{ $order->order_number }}</strong> is reserved for you.
                @if ($expiresAt)
                    Pay before {{ $expiresAt->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('g:i A') }}, or it will be cancelled and the items released.
                @endif
            </p>

            <div class="mt-5 flex items-center justify-between rounded-xl border border-zinc-100 bg-zinc-50 p-4 dark:border-zinc-800 dark:bg-zinc-800/40">
                <span class="text-sm text-zinc-600 dark:text-zinc-300">Amount to pay</span>
                <span class="text-lg font-bold text-zinc-900 dark:text-white">₹{{ number_format($order->grand_total / 100) }}</span>
            </div>

            @if ($errorMessage)
                <div class="mt-4 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900/50 dark:bg-red-950/50 dark:text-red-300">{{ $errorMessage }}</div>
            @endif
            <div x-show="failure" x-cloak class="mt-4 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900/50 dark:bg-red-950/50 dark:text-red-300" x-text="failure"></div>

            <button type="button"
                    wire:click="startPayment"
                    wire:loading.attr="disabled"
                    class="mt-6 w-full rounded-xl bg-orange-600 px-8 py-3.5 text-sm font-bold uppercase tracking-wider text-white shadow-sm hover:bg-orange-700 disabled:opacity-60">
                Pay ₹{{ number_format($order->grand_total / 100) }}
            </button>
            <p class="mt-3 text-center text-xs text-zinc-500 dark:text-zinc-400">UPI, cards, netbanking and wallets. Payments are processed securely by Razorpay.</p>

            <form x-ref="returnForm" method="POST" action="{{ route('payments.return', ['order' => $order->order_number]) }}" class="hidden">
                @csrf
                <input type="hidden" name="razorpay_payment_id" />
                <input type="hidden" name="razorpay_order_id" />
                <input type="hidden" name="razorpay_signature" />
            </form>
        </div>

        <p class="mt-4 text-center text-xs text-zinc-500 dark:text-zinc-400">
            <a href="{{ route('orders.show', ['order' => $order->order_number]) }}" wire:navigate class="hover:underline">View order details</a>
        </p>
    @endif
</div>
