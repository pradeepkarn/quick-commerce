<?php

namespace App\Livewire\Maker;

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerPinService;
use App\Makers\MakerText;
use App\Makers\Models\Maker;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The maker chooses their own PIN (A4a): straight after signing in with a PIN from admin, and from "Change PIN".
 */
new #[Layout('layouts.maker')] class extends Component {
    public string $pin = '';

    public string $confirm = '';

    public function save(MakerPinService $pins): void
    {
        $maker = EnsureMakerSignedIn::current();
        abort_if($maker === null, 403);

        $error = $pins->change($maker, trim($this->pin), trim($this->confirm));
        $this->pin = $this->confirm = '';
        if ($error !== null) {
            $this->addError('pin', MakerText::t($error));

            return;
        }

        // This phone stays signed in on the new PIN; other phones are signed out
        session()->put(EnsureMakerSignedIn::SESSION_PIN, $maker->pin_set_at?->getTimestamp());
        session()->flash('maker_status', MakerText::t('pin_saved'));
        $this->redirectRoute('maker.home');
    }
}; ?>

@php($t = fn (string $key, array $replace = []) => \App\Makers\MakerText::t($key, $replace))

<div class="space-y-5">
    <div>
        <h1 class="text-2xl font-extrabold">{{ $t('set_pin') }}</h1>
        <p class="mt-2 text-base text-zinc-600 dark:text-zinc-400">{{ $t('set_pin_intro') }}</p>
    </div>

    <form wire:submit="save" class="space-y-4 rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900" data-test="maker-pin-form">
        <div>
            <label for="maker-new-pin" class="block text-base font-semibold">{{ $t('new_pin') }}</label>
            <input id="maker-new-pin" type="password" inputmode="numeric" autocomplete="new-password" wire:model="pin" required maxlength="6"
                   class="mt-1 w-full rounded-xl border border-zinc-300 bg-white px-4 py-3 text-lg tracking-[0.4em] dark:border-zinc-700 dark:bg-zinc-800" />
        </div>
        <div>
            <label for="maker-confirm-pin" class="block text-base font-semibold">{{ $t('confirm_pin') }}</label>
            <input id="maker-confirm-pin" type="password" inputmode="numeric" autocomplete="new-password" wire:model="confirm" required maxlength="6"
                   class="mt-1 w-full rounded-xl border border-zinc-300 bg-white px-4 py-3 text-lg tracking-[0.4em] dark:border-zinc-700 dark:bg-zinc-800" />
            @error('pin') <p class="mt-2 text-base font-semibold text-red-600 dark:text-red-400" data-test="maker-pin-error">{{ $message }}</p> @enderror
        </div>
        <button type="submit" class="w-full rounded-xl bg-emerald-600 px-4 py-3.5 text-lg font-bold text-white hover:bg-emerald-700">{{ $t('save_pin') }}</button>
    </form>
</div>
