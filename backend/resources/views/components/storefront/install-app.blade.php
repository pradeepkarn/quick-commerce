{{-- "Get the app": Chrome's own install on Android, the Share steps on iPhone, nothing once it is installed --}}
<div x-data="{
        prompt: window.shopInstallPrompt ?? null,
        installed: window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true,
        ios: /iphone|ipad|ipod/i.test(window.navigator.userAgent),
        install() { this.prompt.prompt(); this.prompt.userChoice.then(() => { this.prompt = null; window.shopInstallPrompt = null }) },
     }"
     x-init="window.addEventListener('shop-install-ready', () => prompt = window.shopInstallPrompt); window.addEventListener('appinstalled', () => { installed = true; prompt = null })"
     x-show="! installed && (prompt || ios)" x-cloak
     {{ $attributes->merge(['class' => 'flex items-center gap-3 rounded-xl border border-zinc-200 bg-white p-3 text-left dark:border-zinc-700 dark:bg-zinc-800']) }}
     data-test="install-app">
    <img src="/icon-192.png" alt="" class="size-10 shrink-0 rounded-lg">
    <div class="min-w-0 flex-1">
        <p class="text-sm font-bold text-zinc-900 dark:text-white">Get the {{ brand_name() }} app</p>
        <p class="text-xs text-zinc-600 dark:text-zinc-400" x-show="! prompt && ios">Tap Share, then "Add to Home Screen".</p>
        <p class="text-xs text-zinc-600 dark:text-zinc-400" x-show="prompt">Opens from your home screen, full screen.</p>
    </div>
    <button type="button" x-show="prompt" x-on:click="install()" class="shrink-0 rounded-lg bg-zinc-900 px-3 py-2 text-xs font-bold text-white dark:bg-white dark:text-zinc-900" data-test="install-app-button">Install</button>
</div>
