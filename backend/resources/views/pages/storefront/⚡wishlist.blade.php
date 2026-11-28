<?php

use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Models\Product;
use App\Reviews\Services\ReviewSummaryService;
use App\Wishlist\WishlistService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The shopper's wishlist (docs/prompts/wishlist-share.md): saved products, newest first. Works for guests (session)
 * and signed-in customers (database).
 */
new #[Layout('layouts.storefront')] #[Title('My Wishlist')] class extends Component {
    /**
     * @return array{available: Collection<int, Product>, unavailable: Collection<int, Product>}
     */
    #[Computed]
    public function items(): array
    {
        $ids = app(WishlistService::class)->ids();
        if ($ids === []) {
            return ['available' => collect(), 'unavailable' => collect()];
        }
        $rank = array_flip($ids);

        $products = Product::query()
            ->whereIn('id', $ids)
            ->with([
                'brand',
                'images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderBy('sort_order'),
                'buyBoxListing.sellerProfile',
                'buyBoxListing.variant',
            ])
            ->get()
            ->sortBy(fn (Product $p) => $rank[$p->id] ?? PHP_INT_MAX)
            ->values();

        $onSale = fn (Product $p) => $p->qc_status === ProductQcStatus::Approved && $p->buy_box_listing_id !== null;

        return ['available' => $products->filter($onSale)->values(), 'unavailable' => $products->reject($onSale)->values()];
    }

    #[Computed]
    public function summaries(): Collection
    {
        if (! config('reviews.enabled', true)) {
            return collect();
        }

        return app(ReviewSummaryService::class)->getSummariesForProducts($this->items['available']->modelKeys());
    }

    public function remove(int $productId): void
    {
        app(WishlistService::class)->remove($productId);
        unset($this->items, $this->summaries);
        $this->dispatch('wishlist-removed', id: $productId);
    }

    /**
     * A heart pressed on this page (resources/js/app.js) changes the list.
     */
    #[On('wishlist-changed')]
    public function refreshList(): void
    {
        unset($this->items, $this->summaries);
    }
}; ?>

@php
    $available = $this->items['available'];
    $unavailable = $this->items['unavailable'];
@endphp

<div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8" data-test="wishlist-page"
     x-on:wishlist-changed.window="$wire.refreshList()"
     x-on:wishlist-removed.window="$store.wishlist && ($store.wishlist.ids = $store.wishlist.ids.filter(x => x !== $event.detail.id))">
    <div class="mb-6 border-b border-zinc-200 pb-5 dark:border-zinc-800">
        <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">My Wishlist</h1>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
            @guest
                Saved on this device. <a href="{{ route('login') }}" class="font-semibold text-amber-600 hover:underline dark:text-amber-400" wire:navigate>Sign in</a> to keep it on every device.
            @else
                Products you saved, newest first.
            @endguest
        </p>
    </div>

    @if ($available->isEmpty() && $unavailable->isEmpty())
        <div class="rounded-2xl border border-zinc-200 bg-white p-12 text-center dark:border-zinc-800 dark:bg-zinc-900" data-test="wishlist-empty">
            <p class="text-lg font-semibold text-zinc-900 dark:text-white">Your wishlist is empty</p>
            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Tap the heart on any product to save it here for later.</p>
            <a href="{{ route('products.index') }}" wire:navigate class="mt-5 inline-block rounded-xl bg-zinc-900 px-5 py-2.5 text-sm font-bold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900">Browse products</a>
        </div>
    @else
        @if ($available->isNotEmpty())
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-5 lg:grid-cols-4">
                @foreach ($available as $product)
                    <div wire:key="wish-{{ $product->id }}">
                        <x-product-card :product="$product" :summary="$this->summaries->get($product->id)" heading-tag="h2" />
                    </div>
                @endforeach
            </div>
        @endif

        @if ($unavailable->isNotEmpty())
            <h2 class="mb-3 mt-10 text-sm font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">Not available right now</h2>
            <ul class="divide-y divide-zinc-100 rounded-xl border border-zinc-200 bg-white dark:divide-zinc-800 dark:border-zinc-800 dark:bg-zinc-900" data-test="wishlist-unavailable">
                @foreach ($unavailable as $product)
                    <li class="flex items-center justify-between gap-4 px-4 py-3" wire:key="wish-off-{{ $product->id }}">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium text-zinc-900 dark:text-white">{{ $product->title }}</p>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">It will be back here when the seller has it on sale again.</p>
                        </div>
                        <button type="button" wire:click="remove({{ $product->id }})" class="shrink-0 text-xs font-semibold text-red-600 hover:underline">Remove</button>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</div>
