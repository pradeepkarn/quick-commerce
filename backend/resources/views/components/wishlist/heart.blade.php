{{-- Save to / remove from the wishlist (docs/prompts/wishlist-share.md). Every heart reads one shared list. --}}
@props([
    'productId',
    // card: a small round button over a product photo; page: a larger button with a label
    'variant' => 'card',
])

@if ($variant === 'page')
    <button type="button" x-data
            x-on:click.prevent.stop="$store.wishlist.toggle({{ (int) $productId }})"
            x-bind:aria-pressed="$store.wishlist.has({{ (int) $productId }}) ? 'true' : 'false'"
            x-bind:disabled="$store.wishlist.busy.includes({{ (int) $productId }})"
            data-test="wishlist-heart"
            {{ $attributes->merge(['class' => 'inline-flex items-center gap-2 rounded-xl border border-zinc-300 bg-white px-4 py-2.5 text-sm font-semibold text-zinc-800 shadow-xs transition hover:bg-zinc-50 disabled:opacity-60 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-100 dark:hover:bg-zinc-700']) }}>
        <svg class="h-5 w-5" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"
             x-bind:class="($store.wishlist.has({{ (int) $productId }}) ? 'fill-rose-500 stroke-rose-500' : 'fill-none') + ($store.wishlist.busy.includes({{ (int) $productId }}) ? ' kh-heartbeat' : '')" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
        </svg>
        <span x-text="$store.wishlist.has({{ (int) $productId }}) ? 'Saved' : 'Save'">Save</span>
    </button>
@else
    <button type="button" x-data
            x-on:click.prevent.stop="$store.wishlist.toggle({{ (int) $productId }})"
            x-bind:aria-pressed="$store.wishlist.has({{ (int) $productId }}) ? 'true' : 'false'"
            x-bind:aria-label="$store.wishlist.has({{ (int) $productId }}) ? 'Remove from wishlist' : 'Save to wishlist'"
            aria-label="Save to wishlist"
            data-test="wishlist-heart"
            {{ $attributes->merge(['class' => 'flex h-9 w-9 items-center justify-center rounded-full bg-white/90 shadow-sm ring-1 ring-zinc-200 backdrop-blur transition hover:scale-105 dark:bg-zinc-900/90 dark:ring-zinc-700']) }}>
        <svg class="h-5 w-5 text-zinc-700 dark:text-zinc-200" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"
             x-bind:class="($store.wishlist.has({{ (int) $productId }}) ? 'fill-rose-500 stroke-rose-500' : 'fill-none') + ($store.wishlist.busy.includes({{ (int) $productId }}) ? ' kh-heartbeat' : '')" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
        </svg>
    </button>
@endif
