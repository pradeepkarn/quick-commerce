<?php

use App\Services\CartService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/*
 * The Cart tab of the phone menu (components/storefront/bottom-nav), with the count kept up to date like the header's.
 */
new class extends Component {
    public bool $active = false;

    #[Computed]
    #[On('cart-updated')]
    public function count(): int
    {
        return app(CartService::class)->count();
    }
}; ?>

<a href="{{ route('cart') }}" wire:navigate @if ($active) aria-current="page" @endif
   class="flex flex-col items-center gap-0.5 px-1 pb-1.5 pt-2 text-[11px] font-semibold {{ $active ? 'text-zinc-900 dark:text-white' : 'text-zinc-500 dark:text-zinc-400' }}" data-test="shop-tab-cart">
    <span class="relative flex h-7 w-12 items-center justify-center rounded-full {{ $active ? 'bg-amber-100 dark:bg-amber-900/40' : '' }}">
        <flux:icon name="shopping-cart" :variant="$active ? 'solid' : 'outline'" class="size-6" />
        @if ($this->count > 0)
            <span class="absolute -right-0.5 -top-1 inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-amber-500 px-1 text-[10px] font-bold text-zinc-900" data-test="shop-tab-cart-count">{{ $this->count > 99 ? '99+' : $this->count }}</span>
        @endif
    </span>
    Cart
</a>
