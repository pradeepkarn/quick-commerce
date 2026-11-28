{{-- Support sign-in (docs/prompts/support-sign-in.md): Super Admins put an account on the support allow-list, and sign
     in as it while it is listed and its owner has switched consent on (both needed) --}}
@props(['account', 'type' => 'user'])
@php
    $admin = auth('admin')->user();
@endphp
@if ($admin instanceof \App\Models\Admin && $admin->isSuperAdmin() && $account)
    @php
        $listed = $account->support_allowed_at !== null;
        $consented = $account->support_access_at !== null;
    @endphp
    <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900" data-test="support-sign-in">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="space-y-0.5">
                <p class="text-sm font-bold text-zinc-900 dark:text-white">Support sign-in</p>
                <p class="text-xs {{ $listed ? 'text-emerald-700 dark:text-emerald-400' : 'text-zinc-500' }}" data-test="support-listed">
                    {{ $listed ? '✓ On the support allow-list' : '✗ Not on the support allow-list' }}
                </p>
                <p class="text-xs {{ $consented ? 'text-emerald-700 dark:text-emerald-400' : 'text-zinc-500' }}" data-test="support-consent">
                    {{ $consented ? '✓ They allowed support to sign in' : '✗ They have not allowed it yet (their settings'.($type === 'maker' ? ', Me tab' : '').')' }}
                </p>
                @if ($account->last_support_signin_at)
                    <p class="text-xs text-zinc-500">Last support sign-in: @datetime($account->last_support_signin_at)</p>
                @endif
            </div>
            <div class="flex flex-col items-end gap-2">
                <form method="POST" action="{{ route('admin.support-session.allow', ['type' => $type, 'id' => $account->getKey()]) }}">
                    @csrf
                    <input type="hidden" name="allowed" value="{{ $listed ? '0' : '1' }}" />
                    <button type="submit" role="switch" aria-checked="{{ $listed ? 'true' : 'false' }}" class="flex items-center gap-2 text-xs font-semibold" data-test="support-allow-toggle">
                        Allow support sign-in for this account
                        <span class="relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition {{ $listed ? 'bg-emerald-600' : 'bg-zinc-300 dark:bg-zinc-600' }}">
                            <span class="inline-block size-4 rounded-full bg-white shadow transition {{ $listed ? 'translate-x-4' : 'translate-x-0.5' }}"></span>
                        </span>
                    </button>
                </form>
                @if ($listed)
                    <form method="POST" action="{{ route('admin.support-session.start', ['type' => $type, 'id' => $account->getKey()]) }}" class="flex flex-wrap items-center gap-2">
                        @csrf
                        <input type="text" name="reason" maxlength="200" placeholder="Reason (optional)" @disabled(! $consented)
                               class="w-48 rounded-lg border border-zinc-300 px-2.5 py-1.5 text-xs disabled:opacity-50 dark:border-zinc-700 dark:bg-zinc-800" />
                        <button type="submit" @disabled(! $consented)
                                class="rounded-lg bg-red-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-40" data-test="support-sign-in-button">
                            Sign in as this user
                        </button>
                    </form>
                @endif
            </div>
        </div>
        @if (session('support_session_error'))
            <p class="mt-2 text-xs font-semibold text-red-600" data-test="support-sign-in-error">{{ session('support_session_error') }}</p>
        @endif
    </div>
@endif
