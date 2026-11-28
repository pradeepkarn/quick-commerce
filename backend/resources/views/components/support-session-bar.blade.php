{{-- Support sign-in (docs/prompts/support-sign-in.md): shown on every page while a Super Admin is signed in as someone --}}
@php($supportSession = app(\App\Services\SupportSignIn::class)->current())
@if ($supportSession)
    <div class="relative z-50 flex items-center justify-between gap-3 bg-red-600 px-4 py-2 text-sm font-semibold text-white" role="status" data-test="support-session-bar">
        <span class="min-w-0 truncate">Support session: signed in as {{ $supportSession['name'] }}</span>
        <form method="POST" action="{{ route('support-session.end') }}" class="shrink-0">
            @csrf
            <button type="submit" class="rounded-lg bg-white px-3 py-1 text-xs font-bold text-red-700 hover:bg-red-50" data-test="support-session-end">End session</button>
        </form>
    </div>
@endif
