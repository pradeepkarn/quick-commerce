<?php

use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Helpdesk\Enums\RequesterType;
use App\Helpdesk\Enums\TicketStatus;
use App\Helpdesk\Models\SupportTicket;
use App\Models\Product;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\Order;
use App\Returns\Enums\ReturnRequestStatus;
use App\Returns\Models\ReturnRequest;
use App\Reviews\Services\ReviewSummaryService;
use App\SEO\SeoData;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Customer home: what needs doing, recent orders, quick numbers, shortcuts and a few deals.
 */
new #[Layout('layouts.app', ['seo' => new SeoData(title: 'Dashboard', robots: 'noindex, follow')])] class extends Component {
    /** Seller order statuses that mean a package is still on its way. */
    private const IN_PROGRESS = [
        SellerOrderStatus::Placed,
        SellerOrderStatus::Confirmed,
        SellerOrderStatus::Packed,
        SellerOrderStatus::Shipped,
    ];

    /**
     * Things waiting on the customer: unpaid orders, returns needing more information and support replies.
     *
     * @return list<array{kind: string, title: string, detail: string, url: string, action: string}>
     */
    #[Computed]
    public function attention(): array
    {
        $userId = auth()->id();
        $items = [];

        $unpaid = Order::query()
            ->where('user_id', $userId)
            ->where('status', OrderStatus::PendingPayment->value)
            ->latest('placed_at')
            ->limit(3)
            ->get();
        foreach ($unpaid as $order) {
            $items[] = [
                'kind' => 'pay',
                'title' => 'Payment not completed for order '.$order->order_number,
                'detail' => '₹'.number_format($order->grand_total / 100).'. Pay now, or the order is cancelled automatically.',
                'url' => route('orders.pay', ['order' => $order->order_number]),
                'action' => 'Pay now',
            ];
        }

        $returns = ReturnRequest::query()
            ->where('user_id', $userId)
            ->where('status', ReturnRequestStatus::InfoRequested->value)
            ->latest()
            ->limit(3)
            ->get(['id', 'order_id']);
        $orderNumbers = Order::query()->whereIn('id', $returns->pluck('order_id'))->pluck('order_number', 'id');
        foreach ($returns as $return) {
            $orderNumber = $orderNumbers[$return->order_id] ?? null;
            if (! $orderNumber) {
                continue;
            }
            $items[] = [
                'kind' => 'return',
                'title' => 'We need more information for your return',
                'detail' => 'Order '.$orderNumber,
                'url' => route('orders.show', ['order' => $orderNumber]),
                'action' => 'Reply',
            ];
        }

        $tickets = SupportTicket::query()
            ->where('user_id', $userId)
            ->where('requester_type', RequesterType::Customer->value)
            ->where(fn ($q) => $q->where('status', TicketStatus::Pending->value)->orWhere('requester_unread', true))
            ->whereNotIn('status', [TicketStatus::Closed->value])
            ->latest('last_message_at')
            ->limit(3)
            ->get();
        foreach ($tickets as $ticket) {
            $items[] = [
                'kind' => 'support',
                'title' => 'Support replied: '.$ticket->subject,
                'detail' => $ticket->status->requesterLabel(),
                'url' => route('support.show', ['ticket' => $ticket->ticket_number]),
                'action' => 'View reply',
            ];
        }

        return $items;
    }

    /**
     * @return Collection<int, Order>
     */
    #[Computed]
    public function recentOrders(): Collection
    {
        return auth()->user()->orders()
            ->with(['sellerOrders.items'])
            ->latest('placed_at')
            ->limit(3)
            ->get();
    }

    /**
     * @return array{in_progress: int, delivered: int, open_tickets: int, addresses: int}
     */
    #[Computed]
    public function counts(): array
    {
        $user = auth()->user();
        $inProgress = array_map(fn (SellerOrderStatus $s) => $s->value, self::IN_PROGRESS);

        return [
            'in_progress' => $user->orders()
                ->whereHas('sellerOrders', fn ($q) => $q->whereIn('status', $inProgress))
                ->count(),
            'delivered' => $user->orders()
                ->whereHas('sellerOrders', fn ($q) => $q->whereIn('status', [
                    SellerOrderStatus::Delivered->value,
                    SellerOrderStatus::PartiallyDelivered->value,
                ]))
                ->count(),
            'open_tickets' => SupportTicket::query()
                ->where('user_id', $user->id)
                ->where('requester_type', RequesterType::Customer->value)
                ->whereNotIn('status', [TicketStatus::Resolved->value, TicketStatus::Closed->value])
                ->count(),
            'addresses' => $user->addresses()->count(),
        ];
    }

    /**
     * Four in-stock products with the biggest discounts (same rule as the home page's deals).
     *
     * @return Collection<int, Product>
     */
    #[Computed]
    public function deals(): Collection
    {
        return Product::query()
            ->where('products.qc_status', ProductQcStatus::Approved)
            ->whereNotNull('products.buy_box_listing_id')
            ->where('in_stock', true)
            ->where('discount_percent', '>', 0)
            ->with([
                'brand',
                'images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderBy('sort_order'),
                'buyBoxListing.sellerProfile',
                'buyBoxListing.variant',
            ])
            ->orderByDesc('discount_percent')
            ->orderByDesc('id')
            ->limit(4)
            ->get();
    }

    #[Computed]
    public function dealSummaries(): Collection
    {
        if (! config('reviews.enabled', true) || $this->deals->isEmpty()) {
            return collect();
        }

        return app(ReviewSummaryService::class)->getSummariesForProducts($this->deals->pluck('id')->all());
    }
}; ?>

<div class="w-full space-y-8" data-test="customer-dashboard">
    {{-- Greeting --}}
    <div class="flex flex-col gap-4 rounded-2xl bg-zinc-900 p-6 text-white sm:flex-row sm:items-center sm:justify-between dark:bg-zinc-800">
        <div>
            <h1 class="text-2xl font-extrabold tracking-tight sm:text-3xl">Hi, {{ \Illuminate\Support\Str::of(auth()->user()->name)->before(' ') }}!</h1>
            <p class="mt-1 text-sm text-zinc-200">Here's what's happening with your orders.</p>
        </div>
        <a href="{{ route('home') }}" wire:navigate class="inline-flex shrink-0 items-center justify-center rounded-xl bg-amber-500 px-5 py-2.5 text-sm font-bold text-zinc-900 shadow-xs hover:bg-amber-400 transition">
            Continue shopping →
        </a>
    </div>

    {{-- Needs your attention --}}
    @if (count($this->attention) > 0)
        <section aria-labelledby="dash-attention" data-test="dashboard-attention">
            <h2 id="dash-attention" class="mb-3 text-lg font-bold text-zinc-900 dark:text-white">Needs your attention</h2>
            <div class="space-y-3">
                @foreach ($this->attention as $item)
                    <div @class([
                        'flex flex-col gap-3 rounded-xl border p-4 sm:flex-row sm:items-center sm:justify-between',
                        'border-red-200 bg-red-50 dark:border-red-900/60 dark:bg-red-950/30' => $item['kind'] === 'pay',
                        'border-amber-200 bg-amber-50 dark:border-amber-900/60 dark:bg-amber-950/30' => $item['kind'] === 'return',
                        'border-sky-200 bg-sky-50 dark:border-sky-900/60 dark:bg-sky-950/30' => $item['kind'] === 'support',
                    ])>
                        <div class="min-w-0">
                            <p class="truncate text-sm font-semibold text-zinc-900 dark:text-white">{{ $item['title'] }}</p>
                            <p class="mt-0.5 text-xs text-zinc-600 dark:text-zinc-300">{{ $item['detail'] }}</p>
                        </div>
                        <a href="{{ $item['url'] }}" wire:navigate @class([
                            'shrink-0 rounded-lg px-4 py-2 text-center text-xs font-bold transition',
                            'bg-orange-600 text-white hover:bg-orange-700' => $item['kind'] === 'pay',
                            'bg-zinc-900 text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900' => $item['kind'] !== 'pay',
                        ])>{{ $item['action'] }}</a>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    {{-- Quick numbers --}}
    <section aria-label="Your account at a glance" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        @php
            $tiles = [
                ['label' => 'Orders on the way', 'value' => $this->counts['in_progress'], 'url' => route('orders.index'), 'tone' => 'bg-amber-50 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300'],
                ['label' => 'Delivered orders', 'value' => $this->counts['delivered'], 'url' => route('orders.index'), 'tone' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300'],
                ['label' => 'Open support requests', 'value' => $this->counts['open_tickets'], 'url' => route('support.index'), 'tone' => 'bg-sky-50 text-sky-700 dark:bg-sky-950/40 dark:text-sky-300'],
                ['label' => 'Saved addresses', 'value' => $this->counts['addresses'], 'url' => route('addresses.index'), 'tone' => 'bg-red-50 text-red-700 dark:bg-red-950/40 dark:text-red-300'],
            ];
        @endphp
        @foreach ($tiles as $tile)
            <a href="{{ $tile['url'] }}" wire:navigate class="group rounded-xl border border-zinc-200 bg-white p-4 shadow-xs transition hover:border-zinc-300 hover:shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
                <span class="inline-flex min-w-9 items-center justify-center rounded-lg px-2 py-1 text-xl font-extrabold {{ $tile['tone'] }}">{{ $tile['value'] }}</span>
                <p class="mt-2 text-xs font-medium text-zinc-600 group-hover:text-zinc-900 dark:text-zinc-400 dark:group-hover:text-white">{{ $tile['label'] }}</p>
            </a>
        @endforeach
    </section>

    {{-- Recent orders --}}
    <section aria-labelledby="dash-orders">
        <div class="mb-3 flex items-end justify-between">
            <h2 id="dash-orders" class="text-lg font-bold text-zinc-900 dark:text-white">Recent orders</h2>
            @if ($this->recentOrders->isNotEmpty())
                <a href="{{ route('orders.index') }}" wire:navigate class="text-xs font-semibold text-amber-600 hover:text-amber-700 dark:text-amber-400">All orders →</a>
            @endif
        </div>

        @if ($this->recentOrders->isEmpty())
            <div class="rounded-xl border border-dashed border-zinc-300 bg-white p-8 text-center dark:border-zinc-700 dark:bg-zinc-900">
                <p class="text-sm font-semibold text-zinc-900 dark:text-white">No orders yet</p>
                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">When you buy something, you can track it here.</p>
                <a href="{{ route('products.index') }}" wire:navigate class="mt-4 inline-flex rounded-xl bg-amber-500 px-5 py-2.5 text-xs font-bold text-zinc-900 hover:bg-amber-400 transition">Start shopping</a>
            </div>
        @else
            <div class="divide-y divide-zinc-100 overflow-hidden rounded-xl border border-zinc-200 bg-white shadow-xs dark:divide-zinc-800 dark:border-zinc-800 dark:bg-zinc-900">
                @foreach ($this->recentOrders as $order)
                    @php
                        $items = $order->sellerOrders->flatMap->items;
                        $first = $items->first();
                    @endphp
                    <div class="flex items-center gap-4 p-4">
                        <div class="h-14 w-14 shrink-0 overflow-hidden rounded-lg border border-zinc-200 bg-white p-1 dark:border-zinc-700">
                            @if ($first)
                                <img src="{{ $first->imageUrl() ?? asset('storage/products/placeholder.svg') }}" alt="{{ $first->title }}" class="h-full w-full object-contain" loading="lazy" />
                            @endif
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-semibold text-zinc-900 dark:text-white">
                                {{ $first?->title ?? 'Order '.$order->order_number }}
                                @if ($items->count() > 1)
                                    <span class="font-normal text-zinc-500 dark:text-zinc-400">+ {{ $items->count() - 1 }} more</span>
                                @endif
                            </p>
                            <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">
                                {{ $order->order_number }} &middot; @datetime($order->placed_at) &middot; ₹{{ number_format($order->grand_total / 100) }}
                            </p>
                        </div>
                        <div class="flex shrink-0 flex-col items-end gap-2 sm:flex-row sm:items-center sm:gap-3">
                            <span @class([
                                'rounded-md px-2 py-0.5 text-[11px] font-bold uppercase',
                                'bg-red-50 text-red-700 dark:bg-red-950/50 dark:text-red-300' => in_array($order->status, [OrderStatus::Cancelled, OrderStatus::PendingPayment], true),
                                'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300' => $order->status === OrderStatus::Completed,
                                'bg-amber-50 text-amber-800 dark:bg-amber-950/50 dark:text-amber-200' => ! in_array($order->status, [OrderStatus::Cancelled, OrderStatus::PendingPayment, OrderStatus::Completed], true),
                            ])>{{ $order->status->label() }}</span>
                            <a href="{{ route('orders.show', ['order' => $order->order_number]) }}" wire:navigate class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs font-semibold text-zinc-800 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700">Track</a>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    {{-- Shortcuts --}}
    <section aria-labelledby="dash-shortcuts">
        <h2 id="dash-shortcuts" class="mb-3 text-lg font-bold text-zinc-900 dark:text-white">Shortcuts</h2>
        @php
            $shortcuts = [
                ['label' => 'My orders', 'hint' => 'Track, cancel or get invoices', 'url' => route('orders.index'), 'icon' => 'M15.75 10.5V6a3.75 3.75 0 10-7.5 0v4.5m11.356-1.993l1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 01-1.12-1.243l1.264-12A1.125 1.125 0 015.513 7.5h12.974c.576 0 1.059.435 1.119 1.007z'],
                ['label' => 'Returns', 'hint' => 'Open an order to return an item', 'url' => route('orders.index'), 'icon' => 'M9 15L3 9m0 0l6-6M3 9h12a6 6 0 010 12h-3'],
                ['label' => 'Wishlist', 'hint' => 'Products you saved for later', 'url' => route('wishlist'), 'icon' => 'M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12z'],
                ['label' => 'Addresses', 'hint' => 'Add or change delivery addresses', 'url' => route('addresses.index'), 'icon' => 'M15 10.5a3 3 0 11-6 0 3 3 0 016 0z M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1115 0z'],
                ['label' => 'Help & Support', 'hint' => 'Ask a question or raise a problem', 'url' => route('support.index'), 'icon' => 'M8.625 12a.375.375 0 11-.75 0 .375.375 0 01.75 0zm4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 01-2.555-.337A5.972 5.972 0 015.41 20.97a5.969 5.969 0 01-.474-.065 4.48 4.48 0 00.978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25z'],
                ['label' => 'Account settings', 'hint' => 'Name, email, password', 'url' => route('profile.edit'), 'icon' => 'M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.325.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 011.37.49l1.296 2.247a1.125 1.125 0 01-.26 1.431l-1.003.827c-.293.241-.438.613-.43.992a7.723 7.723 0 010 .255c-.008.378.137.75.43.991l1.004.827c.424.35.534.955.26 1.43l-1.298 2.247a1.125 1.125 0 01-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.47 6.47 0 01-.22.128c-.331.183-.581.495-.644.869l-.213 1.281c-.09.543-.56.94-1.11.94h-2.594c-.55 0-1.019-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 01-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 01-1.369-.49l-1.297-2.247a1.125 1.125 0 01.26-1.431l1.004-.827c.292-.24.437-.613.43-.991a6.932 6.932 0 010-.255c.007-.38-.138-.751-.43-.992l-1.004-.827a1.125 1.125 0 01-.26-1.43l1.297-2.247a1.125 1.125 0 011.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.086.22-.128.332-.183.582-.495.644-.869l.214-1.28z M15 12a3 3 0 11-6 0 3 3 0 016 0z'],
            ];
        @endphp
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($shortcuts as $s)
                <a href="{{ $s['url'] }}" wire:navigate class="flex items-center gap-3 rounded-xl border border-zinc-200 bg-white p-4 transition hover:border-zinc-300 hover:bg-zinc-50 dark:border-zinc-800 dark:bg-zinc-900 dark:hover:bg-zinc-800">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-amber-50 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300">
                        <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="{{ $s['icon'] }}" />
                        </svg>
                    </span>
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold text-zinc-900 dark:text-white">{{ $s['label'] }}</span>
                        <span class="block truncate text-xs text-zinc-500 dark:text-zinc-400">{{ $s['hint'] }}</span>
                    </span>
                </a>
            @endforeach
        </div>
    </section>

    {{-- What they looked at (with their consent), or what is new: docs/prompts/visitor-insights.md, T3 --}}
    <livewire:recommendations spot="dashboard" lazy />

    {{-- For you --}}
    @if ($this->deals->isNotEmpty())
        <section aria-labelledby="dash-deals">
            <div class="mb-3 flex items-end justify-between">
                <div>
                    <h2 id="dash-deals" class="text-lg font-bold text-zinc-900 dark:text-white">Today's best deals</h2>
                    <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">The biggest discounts on items in stock.</p>
                </div>
                <a href="{{ route('products.index', ['sort' => 'discount_desc']) }}" wire:navigate class="shrink-0 text-xs font-semibold text-amber-600 hover:text-amber-700 dark:text-amber-400">All deals →</a>
            </div>
            <div class="grid grid-cols-2 gap-3 sm:gap-5 lg:grid-cols-4">
                @foreach ($this->deals as $product)
                    <x-product-card
                        :product="$product"
                        :summary="$this->dealSummaries->get($product->id)"
                        heading-tag="h3"
                        sizes="(min-width: 1024px) 240px, 50vw"
                    />
                @endforeach
            </div>
        </section>
    @endif
</div>
