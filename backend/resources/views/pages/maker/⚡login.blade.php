<?php

namespace App\Livewire\Maker;

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerPinService;
use App\Makers\MakerText;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Makers sign in with mobile and PIN (docs/prompts/artisan-makers.md, A4a). Five wrong PINs lock that mobile for 15
 * minutes; one phone or network gets at most 20 tries in 15 minutes whatever mobile it types.
 */
new #[Layout('layouts.maker')] class extends Component {
    public const IP_TRIES = 20;

    public string $mobile = '';

    public string $pin = '';

    public bool $remember = true;

    public function mount(): void
    {
        if (Auth::guard('maker')->check()) {
            $this->redirectRoute('maker.home');
        }
    }

    public function signIn(MakerPinService $pins): void
    {
        $this->resetErrorBag();
        $ipKey = 'maker-login:'.request()->ip();
        if (RateLimiter::tooManyAttempts($ipKey, self::IP_TRIES)) {
            $this->addError('pin', MakerText::t('too_many', ['minutes' => (int) ceil(RateLimiter::availableIn($ipKey) / 60)]));

            return;
        }
        RateLimiter::hit($ipKey, MakerPinService::LOCK_MINUTES * 60);

        $result = $pins->attempt($this->mobile, trim($this->pin));
        $this->pin = '';
        $maker = $result['maker'];
        if ($maker === null) {
            $this->addError('pin', $result['error'] === 'locked'
                ? MakerText::t('locked', ['minutes' => $result['minutes']])
                : MakerText::t('wrong'));

            return;
        }

        Auth::guard('maker')->login($maker, $this->remember);
        session()->regenerate();
        session()->put(EnsureMakerSignedIn::SESSION_PIN, $maker->pin_set_at?->getTimestamp());
        if (! session()->has('maker_lang') && \App\Makers\MakerText::supports($maker->language)) {
            session()->put('maker_lang', $maker->language);
        }

        $this->redirectRoute($maker->pin_must_change ? 'maker.pin' : 'maker.home');
    }
}; ?>

@php($t = fn (string $key, array $replace = []) => \App\Makers\MakerText::t($key, $replace))

<div class="space-y-5">
    <div>
        <h1 class="text-2xl font-extrabold">{{ $t('sign_in') }}</h1>
        <p class="mt-2 text-base text-zinc-600 dark:text-zinc-400">{{ $t('sign_in_intro') }}</p>
    </div>

    <form wire:submit="signIn" class="space-y-4 rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900" data-test="maker-login-form">
        <div>
            <label for="maker-mobile" class="block text-base font-semibold">{{ $t('mobile') }}</label>
            <input id="maker-mobile" type="tel" inputmode="numeric" autocomplete="tel" wire:model="mobile" required maxlength="16"
                   class="mt-1 w-full rounded-xl border border-zinc-300 bg-white px-4 py-3 text-lg dark:border-zinc-700 dark:bg-zinc-800" />
        </div>
        <div>
            <label for="maker-pin" class="block text-base font-semibold">{{ $t('pin') }}</label>
            <input id="maker-pin" type="password" inputmode="numeric" autocomplete="current-password" wire:model="pin" required maxlength="6"
                   class="mt-1 w-full rounded-xl border border-zinc-300 bg-white px-4 py-3 text-lg tracking-[0.4em] dark:border-zinc-700 dark:bg-zinc-800" />
            @error('pin') <p class="mt-2 text-base font-semibold text-red-600 dark:text-red-400" data-test="maker-login-error">{{ $message }}</p> @enderror
        </div>
        <label class="flex items-center gap-3 text-base">
            <input type="checkbox" wire:model="remember" class="size-5 rounded border-zinc-300" />
            {{ $t('stay') }}
        </label>
        <button type="submit" class="w-full rounded-xl bg-emerald-600 px-4 py-3.5 text-lg font-bold text-white hover:bg-emerald-700" wire:loading.attr="disabled">{{ $t('sign_in') }}</button>
    </form>

    <p class="text-center text-base text-zinc-600 dark:text-zinc-400">{{ $t('no_pin') }}</p>
</div>
