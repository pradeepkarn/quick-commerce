@php
    use App\Makers\MakerText;
    $t = fn (string $key, array $replace = []) => MakerText::t($key, $replace);
    $signedIn = auth('maker')->check();
    $route = (string) request()->route()?->getName();

    // The app's five tabs; inner pages light up the tab they belong to
    $tabs = [
        ['route' => 'maker.home', 'key' => 'nav_home', 'icon' => 'home', 'match' => ['maker.home']],
        ['route' => 'maker.products', 'key' => 'nav_products', 'icon' => 'shopping-bag', 'match' => ['maker.products', 'maker.products.*', 'maker.on-sale']],
        ['route' => 'maker.orders', 'key' => 'nav_orders', 'icon' => 'clipboard-document-list', 'match' => ['maker.orders', 'maker.orders.*']],
        ['route' => 'maker.money', 'key' => 'nav_money', 'icon' => 'banknotes', 'match' => ['maker.money']],
        ['route' => 'maker.me', 'key' => 'nav_me', 'icon' => 'user-circle', 'match' => ['maker.me', 'maker.pickup', 'maker.shipping-check', 'maker.pin']],
    ];
    $showTabs = $signedIn && ! in_array($route, ['maker.login', 'maker.pin'], true) && ! auth('maker')->user()?->pin_must_change;

    // Top bar: the page's name, and a back arrow on pages inside a tab
    $titles = [
        'maker.products' => 'nav_products', 'maker.products.new' => 'new_product', 'maker.products.edit' => 'edit_product',
        'maker.on-sale' => 'on_sale_title', 'maker.orders' => 'orders', 'maker.orders.show' => 'orders', 'maker.money' => 'money',
        'maker.pickup' => 'pickup_title', 'maker.shipping-check' => 'ship_check_title', 'maker.me' => 'me_title', 'maker.pin' => 'change_pin',
    ];
    $parents = [
        'maker.products.new' => 'maker.products', 'maker.products.edit' => 'maker.products', 'maker.on-sale' => 'maker.products',
        'maker.orders.show' => 'maker.orders', 'maker.pickup' => 'maker.me', 'maker.shipping-check' => 'maker.me',
    ];
    // Changing a PIN they chose goes back to Me; a first PIN admin asks for has nowhere to go back to
    if ($signedIn && ! auth('maker')->user()?->pin_must_change) {
        $parents['maker.pin'] = 'maker.me';
    }
    $pageTitle = isset($titles[$route]) ? $t($titles[$route]) : null;
    $back = $signedIn && isset($parents[$route]) ? route($parents[$route]) : null;
@endphp
<!DOCTYPE html>
<html lang="{{ MakerText::lang() }}">
    <head>
        @include('partials.head', ['title' => $t('title').' · '.brand_name(), 'manifest' => '/maker.webmanifest'])
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-title" content="{{ $t('app_name') }}">
    </head>
    {{-- The maker's own page (docs/prompts/artisan-makers.md, A4): phone first, Hindi or English, large buttons, an app's tabs --}}
    <body class="brand min-h-screen bg-zinc-100 font-sans text-zinc-900 antialiased dark:bg-zinc-950 dark:text-zinc-100">
        <x-support-session-bar />
        <header class="sticky top-0 z-30 border-b border-zinc-200 bg-white/95 backdrop-blur dark:border-zinc-800 dark:bg-zinc-900/95" data-test="maker-top-bar">
            <div class="mx-auto flex h-14 max-w-lg items-center gap-2 px-3">
                @if ($back)
                    <a href="{{ $back }}" class="-ml-1 flex size-10 items-center justify-center rounded-full text-zinc-700 hover:bg-zinc-100 dark:text-zinc-200 dark:hover:bg-zinc-800" aria-label="{{ trim($t('back'), '← ') }}" data-test="maker-back">
                        <flux:icon.arrow-left class="size-6" />
                    </a>
                @endif
                @if ($pageTitle)
                    <p class="min-w-0 flex-1 truncate text-lg font-bold" data-test="maker-page-title">{{ $pageTitle }}</p>
                @else
                    <a href="{{ $signedIn ? route('maker.home') : route('maker.login') }}" class="flex flex-1 items-center" aria-label="{{ brand_name() }}">
                        <x-brand.logo area="storefront" size="lg" />
                    </a>
                @endif
                @php
                    $languages = MakerText::languages();
                    $others = array_diff_key($languages, [MakerText::lang() => true]);
                @endphp
                @if (count($others) === 1)
                    <form method="POST" action="{{ route('maker.language', array_key_first($others)) }}">
                        @csrf
                        <button type="submit" class="rounded-full border border-zinc-300 px-3 py-1.5 text-sm font-semibold text-zinc-700 dark:border-zinc-700 dark:text-zinc-200" data-test="maker-language">{{ reset($others) }}</button>
                    </form>
                @else
                    <details class="relative" data-test="maker-language-menu">
                        <summary class="flex cursor-pointer list-none items-center gap-1 rounded-full border border-zinc-300 px-3 py-1.5 text-sm font-semibold text-zinc-700 dark:border-zinc-700 dark:text-zinc-200">
                            <flux:icon.language class="size-4" /> {{ $languages[MakerText::lang()] }}
                        </summary>
                        <div class="absolute right-0 z-40 mt-2 w-44 overflow-hidden rounded-xl bg-white shadow-lg ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-700">
                            @foreach ($others as $code => $name)
                                <form method="POST" action="{{ route('maker.language', $code) }}">
                                    @csrf
                                    <button type="submit" lang="{{ $code }}" class="block w-full px-4 py-3 text-left text-base hover:bg-zinc-100 dark:hover:bg-zinc-800" data-test="maker-language-{{ $code }}">{{ $name }}</button>
                                </form>
                            @endforeach
                        </div>
                    </details>
                @endif
                @if ($signedIn && ! $showTabs)
                    <form method="POST" action="{{ route('maker.logout') }}">
                        @csrf
                        <button type="submit" class="rounded-full px-3 py-1.5 text-sm font-semibold text-zinc-600 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800" data-test="maker-logout">{{ $t('sign_out') }}</button>
                    </form>
                @endif
            </div>
        </header>

        <main class="mx-auto max-w-lg px-4 pt-5 {{ $showTabs ? 'pb-28' : 'pb-8' }}">
            {{ $slot }}
        </main>

        @if ($showTabs)
            <nav class="fixed inset-x-0 bottom-0 z-30 border-t border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900" style="padding-bottom: env(safe-area-inset-bottom)" data-test="maker-tabs">
                <ul class="mx-auto grid max-w-lg grid-cols-5">
                    @foreach ($tabs as $tab)
                        @php($active = request()->routeIs(...$tab['match']))
                        <li>
                            <a href="{{ route($tab['route']) }}" @if ($active) aria-current="page" @endif
                               class="flex flex-col items-center gap-0.5 px-1 pb-2 pt-2.5 text-xs font-semibold {{ $active ? 'text-emerald-700 dark:text-emerald-400' : 'text-zinc-500 dark:text-zinc-400' }}"
                               data-test="maker-tab-{{ $tab['key'] }}">
                                <span class="flex h-7 w-12 items-center justify-center rounded-full {{ $active ? 'bg-emerald-100 dark:bg-emerald-950' : '' }}">
                                    <flux:icon :name="$tab['icon']" :variant="$active ? 'solid' : 'outline'" class="size-6" />
                                </span>
                                {{ $t($tab['key']) }}
                            </a>
                        </li>
                    @endforeach
                </ul>
            </nav>
        @else
            <footer class="mx-auto max-w-lg px-4 pb-8 text-center text-sm text-zinc-500">{{ $t('help') }}</footer>
        @endif

        @fluxScripts
        <script>
            // The maker app: installable, with a friendly page when offline (public/maker-sw.js)
            if ('serviceWorker' in navigator) {
                window.addEventListener('load', () => navigator.serviceWorker.register('/maker-sw.js', { scope: '/maker' }).catch(() => {}));
            }
            // Chrome offers "Install" once per page load: keep it for the Me tab's button
            window.addEventListener('beforeinstallprompt', (event) => {
                event.preventDefault();
                window.makerInstallPrompt = event;
                window.dispatchEvent(new Event('maker-install-ready'));
            });
        </script>
    </body>
</html>
