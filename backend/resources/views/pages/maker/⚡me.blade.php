<?php

namespace App\Livewire\Maker;

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\Models\Maker;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The maker's "Me" tab (app layout U1): pickup address, shipping cost check, PIN, language, opening it like an app,
 * help and signing out, in one place.
 */
new #[Layout('layouts.maker')] class extends Component {
    public function maker(): Maker
    {
        $maker = EnsureMakerSignedIn::current();
        abort_if($maker === null, 403);

        return $maker;
    }

    /** Support sign-in (docs/prompts/support-sign-in.md): the maker lets Khilauna support sign in to their page */
    public function toggleSupportAccess(): void
    {
        $maker = $this->maker();
        abort_if($maker->support_allowed_at === null, 403);
        $on = $maker->support_access_at === null;
        $maker->forceFill(['support_access_at' => $on ? now() : null])->save();
        \App\Services\AdminActivityLogger::log($on ? 'support_access.allowed' : 'support_access.withdrawn', $maker, ['by' => 'the maker']);
    }
}; ?>

@php
    $t = fn (string $key, array $replace = []) => \App\Makers\MakerText::t($key, $replace);
    $maker = $this->maker();
    $card = 'rounded-2xl bg-white shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800';
    $row = 'flex items-center gap-3 px-4 py-3.5';
    $iconBox = 'flex size-10 shrink-0 items-center justify-center rounded-full bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200';
@endphp

<div class="space-y-5" data-test="maker-me">
    <div class="flex items-center gap-3">
        <span class="flex size-14 items-center justify-center rounded-full bg-emerald-600 text-2xl font-extrabold text-white">{{ mb_strtoupper(mb_substr((string) ($maker->group_name ?: $maker->name), 0, 1)) }}</span>
        <div class="min-w-0">
            <p class="truncate text-xl font-extrabold">{{ $maker->group_name ?: $maker->name }}</p>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ collect([$maker->name !== ($maker->group_name ?: $maker->name) ? $maker->name : null, $maker->district, $maker->state])->filter()->implode(' · ') }}</p>
        </div>
    </div>

    {{-- Pickup address: where the courier collects their parcels --}}
    <section class="{{ $card }} p-4" data-test="maker-pickup-card">
        <div class="flex items-center justify-between gap-3">
            <h2 class="flex items-center gap-2 text-lg font-bold"><flux:icon.map-pin class="size-5" /> {{ $t('pickup_title') }}</h2>
            @if ($maker->hasPickupAddress())
                <a href="{{ route('maker.pickup') }}" class="text-base font-semibold text-emerald-700 dark:text-emerald-400" data-test="maker-pickup-link">{{ $t('pickup_edit') }}</a>
            @endif
        </div>
        @if ($maker->hasPickupAddress())
            <p class="mt-2 text-base">{{ $maker->pickup_name }}, {{ $maker->pickupAddressLine() }}</p>
        @else
            <a href="{{ route('maker.pickup') }}" class="mt-3 block rounded-xl border border-dashed border-emerald-500 p-3 text-center text-base font-semibold text-emerald-700 dark:text-emerald-400">{{ $t('pickup_missing') }}</a>
        @endif
    </section>

    <section class="{{ $card }} divide-y divide-zinc-100 dark:divide-zinc-800">
        <a href="{{ route('maker.shipping-check') }}" class="{{ $row }}" data-test="maker-ship-check-link">
            <span class="{{ $iconBox }}"><flux:icon.truck class="size-5" /></span>
            <span class="min-w-0 flex-1">
                <span class="block text-base font-semibold">{{ $t('ship_check_title') }}</span>
                <span class="block text-sm text-zinc-500 dark:text-zinc-400">{{ $t('ship_check_intro') }}</span>
            </span>
            <flux:icon.chevron-right class="size-5 shrink-0 text-zinc-400" />
        </a>
        <a href="{{ route('home') }}" class="{{ $row }}" data-test="maker-open-shop">
            <span class="{{ $iconBox }}"><flux:icon.shopping-bag class="size-5" /></span>
            <span class="flex-1 text-base font-semibold">{{ $t('open_shop') }}</span>
            <flux:icon.arrow-top-right-on-square class="size-5 shrink-0 text-zinc-400" />
        </a>
        <a href="{{ route('maker.pin') }}" class="{{ $row }}" data-test="maker-change-pin">
            <span class="{{ $iconBox }}"><flux:icon.key class="size-5" /></span>
            <span class="flex-1 text-base font-semibold">{{ $t('change_pin') }}</span>
            <flux:icon.chevron-right class="size-5 shrink-0 text-zinc-400" />
        </a>
        <div class="{{ $row }} flex-wrap" data-test="maker-me-language">
            <span class="{{ $iconBox }}"><flux:icon.language class="size-5" /></span>
            <span class="flex-1 text-base font-semibold">{{ $t('language') }}</span>
            <span class="flex w-full flex-wrap gap-2 pl-13">
                @foreach (\App\Makers\MakerText::languages() as $code => $name)
                    @if ($code === \App\Makers\MakerText::lang())
                        <span lang="{{ $code }}" class="rounded-full bg-emerald-600 px-3 py-1.5 text-sm font-semibold text-white" aria-current="true">{{ $name }}</span>
                    @else
                        <form method="POST" action="{{ route('maker.language', $code) }}">
                            @csrf
                            <button type="submit" lang="{{ $code }}" class="rounded-full border border-zinc-300 px-3 py-1.5 text-sm font-semibold dark:border-zinc-700" data-test="maker-me-language-{{ $code }}">{{ $name }}</button>
                        </form>
                    @endif
                @endforeach
            </span>
        </div>
    </section>

    {{-- Support sign-in: shown only once a Super Admin put this maker on the support allow-list --}}
    @if ($maker->support_allowed_at !== null)
    <section class="{{ $card }} p-4" data-test="maker-support-access">
        <button type="button" wire:click="toggleSupportAccess" role="switch" aria-checked="{{ $maker->support_access_at ? 'true' : 'false' }}" class="flex w-full items-center justify-between gap-3 text-left" data-test="maker-support-toggle">
            <span>
                <span class="block text-base font-semibold">{{ $t('support_access') }}</span>
                <span class="block text-sm text-zinc-600 dark:text-zinc-400">{{ $t('support_access_hint') }}</span>
            </span>
            <span class="relative inline-flex h-7 w-12 shrink-0 items-center rounded-full transition {{ $maker->support_access_at ? 'bg-emerald-600' : 'bg-zinc-300 dark:bg-zinc-600' }}">
                <span class="inline-block size-5 rounded-full bg-white shadow transition {{ $maker->support_access_at ? 'translate-x-6' : 'translate-x-1' }}"></span>
            </span>
        </button>
        @if ($maker->last_support_signin_at)
            <p class="mt-2 text-sm text-zinc-500">{{ $t('support_last', ['date' => $maker->last_support_signin_at->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d M Y, g:i a')]) }}</p>
        @endif
    </section>
    @endif

    {{-- Open it from the phone's home screen like an app --}}
    <section class="{{ $card }} p-4" data-test="maker-install"
             x-data="{ prompt: window.makerInstallPrompt ?? null, done: window.matchMedia('(display-mode: standalone)').matches }"
             x-init="window.addEventListener('maker-install-ready', () => prompt = window.makerInstallPrompt); window.addEventListener('appinstalled', () => { done = true; prompt = null })">
        <h2 class="flex items-center gap-2 text-lg font-bold"><flux:icon.device-phone-mobile class="size-5" /> {{ $t('install_title') }}</h2>
        <template x-if="done">
            <p class="mt-2 text-base text-emerald-700 dark:text-emerald-400">{{ $t('install_done') }}</p>
        </template>
        <template x-if="! done">
            <div>
                <p class="mt-2 text-base text-zinc-600 dark:text-zinc-400">{{ $t('install_hint') }}</p>
                <button type="button" x-show="prompt" x-cloak x-on:click="prompt.prompt(); prompt.userChoice.then(() => { prompt = null; window.makerInstallPrompt = null })"
                        class="mt-3 flex w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3 text-lg font-bold text-white hover:bg-emerald-700" data-test="maker-install-button">
                    <flux:icon.arrow-down-tray class="size-6" /> {{ $t('install_button') }}
                </button>
            </div>
        </template>
    </section>

    <p class="flex items-center gap-2 px-1 text-base text-zinc-600 dark:text-zinc-400"><flux:icon.chat-bubble-left-right class="size-5 shrink-0" /> {{ $t('help') }}</p>

    <form method="POST" action="{{ route('maker.logout') }}">
        @csrf
        <button type="submit" class="flex w-full items-center justify-center gap-2 rounded-xl border border-zinc-300 bg-white px-4 py-3 text-base font-semibold text-red-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-red-400" data-test="maker-logout">
            <flux:icon.arrow-right-start-on-rectangle class="size-5" /> {{ $t('sign_out') }}
        </button>
    </form>
</div>
