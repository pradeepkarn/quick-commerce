<?php

use App\Models\User;
use App\Services\AdminActivityLogger;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/*
 * Support sign-in (docs/prompts/support-sign-in.md): the person's own switch letting Khilauna support sign in to
 * their account. Off by default; on until they switch it off. Shown in Account Settings and Seller Settings, and only
 * once a Super Admin has put the account on the support allow-list: nobody else sees the option at all.
 */
new class extends Component {
    public function user(): User
    {
        $user = Auth::guard('web')->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    public function toggle(): void
    {
        $user = $this->user();
        abort_if($user->support_allowed_at === null, 403);
        $on = $user->support_access_at === null;
        $user->forceFill(['support_access_at' => $on ? now() : null])->save();
        AdminActivityLogger::log($on ? 'support_access.allowed' : 'support_access.withdrawn', $user, ['by' => 'the user']);
    }
}; ?>

@php($user = $this->user())
<div>
@if ($user->support_allowed_at !== null)
<section class="space-y-3" data-test="support-access">
    <div>
        <flux:heading>{{ __('Support access') }}</flux:heading>
        <flux:subheading>{{ __('Let :brand support sign in to your account to help you, for example to update your products. Everything support does is recorded. Switch it off any time.', ['brand' => brand_name()]) }}</flux:subheading>
    </div>
    <button type="button" wire:click="toggle" role="switch" aria-checked="{{ $user->support_access_at ? 'true' : 'false' }}"
            class="flex w-full max-w-md items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-white px-4 py-3 text-left dark:border-zinc-700 dark:bg-zinc-900" data-test="support-access-toggle">
        <span class="text-sm font-semibold">{{ __('Allow :brand support to sign in to my account', ['brand' => brand_name()]) }}</span>
        <span class="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition {{ $user->support_access_at ? 'bg-emerald-600' : 'bg-zinc-300 dark:bg-zinc-600' }}">
            <span class="inline-block size-5 rounded-full bg-white shadow transition {{ $user->support_access_at ? 'translate-x-5' : 'translate-x-0.5' }}"></span>
        </span>
    </button>
    @if ($user->last_support_signin_at)
        <p class="text-xs text-zinc-500" data-test="support-access-last">{{ __('Last support sign-in:') }} @datetime($user->last_support_signin_at)</p>
    @endif
</section>
@endif
</div>
