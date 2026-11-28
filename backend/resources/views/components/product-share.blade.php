{{--
    Share a product (docs/prompts/wishlist-share.md). Phones and browsers that support it open the device's own share
    sheet; otherwise a small menu. Each link carries utm_source=share&utm_medium=<where> for visitor insights.
--}}
@props(['url', 'title'])

@php
    $withSource = fn (string $medium) => $url.(str_contains($url, '?') ? '&' : '?').'utm_source=share&utm_medium='.$medium;
    $text = $title.' on '.brand_name();
    // Simple glyphs in each service's colour (drawn for this menu, not copied logos)
    $links = [
        'whatsapp' => ['label' => 'WhatsApp', 'href' => 'https://wa.me/?text='.rawurlencode($text.' '.$withSource('whatsapp')),
            'icon' => '<svg viewBox="0 0 24 24" class="h-5 w-5" aria-hidden="true"><path fill="#25D366" d="M12 2a10 10 0 0 0-8.66 15l-1.3 4.76 4.88-1.28A10 10 0 1 0 12 2Z"/><path fill="#fff" d="M9.1 7.2c.2 0 .4 0 .6.5l.8 1.9c.1.2.1.4 0 .6l-.6.8c-.1.2-.1.3 0 .5.5.9 1.6 2 2.6 2.5.2.1.4.1.5 0l.8-1c.2-.2.4-.2.6-.1l1.9.9c.3.1.4.3.3.6-.1.8-.9 1.7-1.7 1.8-1 .2-2.6-.3-4.3-1.9-1.8-1.6-2.6-3.3-2.5-4.4.1-.9.6-1.7 1-1.7Z"/></svg>'],
        'facebook' => ['label' => 'Facebook', 'href' => 'https://www.facebook.com/sharer/sharer.php?u='.rawurlencode($withSource('facebook')),
            'icon' => '<svg viewBox="0 0 24 24" class="h-5 w-5" aria-hidden="true"><circle cx="12" cy="12" r="10" fill="#1877F2"/><path fill="#fff" d="M13.2 21.9v-7h2.3l.4-2.8h-2.7v-1.7c0-.8.3-1.4 1.4-1.4H16V6.6c-.3 0-1.1-.1-2-.1-2 0-3.5 1.2-3.5 3.5v2.1H8.2v2.8h2.3v7Z"/></svg>'],
        'x' => ['label' => 'X', 'href' => 'https://twitter.com/intent/tweet?text='.rawurlencode($text).'&url='.rawurlencode($withSource('x')),
            'icon' => '<svg viewBox="0 0 24 24" class="h-5 w-5" aria-hidden="true"><rect width="24" height="24" rx="6" class="fill-zinc-900 dark:fill-white"/><path d="M7 6.5h2.6l2.7 3.8 3.2-3.8h1.4l-4 4.7 4.4 6.3h-2.6l-2.9-4.1-3.5 4.1H6.9l4.3-5Z" class="fill-white dark:fill-zinc-900"/></svg>'],
        'email' => ['label' => 'Email', 'href' => 'mailto:?subject='.rawurlencode($text).'&body='.rawurlencode($withSource('email')),
            'icon' => '<svg viewBox="0 0 24 24" class="h-5 w-5 text-amber-600 dark:text-amber-400" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 0 1-2.25 2.25h-15a2.25 2.25 0 0 1-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25m19.5 0-9.75 6.75L2.25 6.75"/></svg>'],
    ];
@endphp

<div class="relative" data-test="product-share"
     x-data="{
        open: false,
        copied: false,
        async share() {
            // The device's own share sheet on phones and tablets; on a computer the menu is handier
            if (navigator.share && window.matchMedia('(pointer: coarse)').matches) {
                try { await navigator.share({ title: @js($text), url: @js($withSource('device')) }); } catch (e) {}
                return;
            }
            this.open = ! this.open;
        },
        async copy() {
            try { await navigator.clipboard.writeText(@js($withSource('copy'))); this.copied = true; setTimeout(() => this.copied = false, 2000); } catch (e) {}
        },
     }"
     x-on:click.outside="open = false" x-on:keydown.escape.window="open = false">
    <button type="button" x-on:click="share()" x-bind:aria-expanded="open ? 'true' : 'false'" data-test="share-button"
            class="inline-flex items-center gap-2 rounded-xl border border-zinc-300 bg-white px-4 py-2.5 text-sm font-semibold text-zinc-800 shadow-xs transition hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-100 dark:hover:bg-zinc-700">
        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M7.217 10.907a2.25 2.25 0 1 0 0 2.186m0-2.186c.18.324.283.696.283 1.093s-.103.77-.283 1.093m0-2.186 9.566-5.314m-9.566 7.5 9.566 5.314m0 0a2.25 2.25 0 1 0 3.935 2.186 2.25 2.25 0 0 0-3.935-2.186Zm0-12.814a2.25 2.25 0 1 0 3.933-2.185 2.25 2.25 0 0 0-3.933 2.185Z" />
        </svg>
        Share
    </button>

    <div x-cloak x-show="open" x-transition.origin.top.left
         class="absolute left-0 z-30 mt-2 w-52 overflow-hidden rounded-xl border border-zinc-200 bg-white py-1 text-sm shadow-lg dark:border-zinc-700 dark:bg-zinc-900" role="menu">
        @foreach ($links as $key => $link)
            <a href="{{ $link['href'] }}" target="_blank" rel="noopener noreferrer" role="menuitem" data-test="share-{{ $key }}"
               class="flex items-center gap-3 px-4 py-2 text-zinc-700 hover:bg-zinc-50 dark:text-zinc-200 dark:hover:bg-zinc-800">{!! $link['icon'] !!}<span>{{ $link['label'] }}</span></a>
        @endforeach
        <button type="button" x-on:click="copy()" role="menuitem" data-test="share-copy"
                class="flex w-full items-center gap-3 px-4 py-2 text-left text-zinc-700 hover:bg-zinc-50 dark:text-zinc-200 dark:hover:bg-zinc-800">
            <svg viewBox="0 0 24 24" class="h-5 w-5 text-zinc-500 dark:text-zinc-400" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13.19 8.688a4.5 4.5 0 0 1 1.242 7.244l-4.5 4.5a4.5 4.5 0 0 1-6.364-6.364l1.757-1.757m13.35-.622 1.757-1.757a4.5 4.5 0 0 0-6.364-6.364l-4.5 4.5a4.5 4.5 0 0 0 1.242 7.244"/></svg>
            <span x-show="! copied">Copy link</span>
            <span x-show="copied" class="font-semibold text-emerald-600 dark:text-emerald-400">Link copied</span>
        </button>
    </div>
</div>
