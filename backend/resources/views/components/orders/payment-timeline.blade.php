@props(['order'])

{{-- What happened to the customer's money, in date order (docs/prompts/order-alerts.md, R2) --}}
@php
    $steps = \App\Orders\Support\PaymentTimeline::for($order);
@endphp
@if ($steps !== [])
    <div class="border-t border-zinc-100 pt-3 dark:border-zinc-800" data-test="payment-timeline">
        <p class="text-xs font-bold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Payment</p>
        <ol class="mt-3 space-y-3">
            @foreach ($steps as $step)
                @php
                    $dot = match ($step['tone']) {
                        \App\Orders\Support\PaymentTimeline::TONE_DONE => 'bg-emerald-500',
                        \App\Orders\Support\PaymentTimeline::TONE_PROBLEM => 'bg-rose-500',
                        default => 'bg-amber-400',
                    };
                @endphp
                <li class="relative flex gap-3 text-xs" data-test="payment-step">
                    <span class="mt-1 size-2.5 shrink-0 rounded-full {{ $dot }}" aria-hidden="true"></span>
                    <div class="min-w-0">
                        <p class="font-semibold text-zinc-800 dark:text-zinc-100">{{ $step['title'] }}</p>
                        @if ($step['detail'])
                            <p class="mt-0.5 text-zinc-500 dark:text-zinc-400">{{ $step['detail'] }}</p>
                        @endif
                        <p class="mt-0.5 text-[11px] text-zinc-400 dark:text-zinc-500">@datetime($step['at'])</p>
                    </div>
                </li>
            @endforeach
        </ol>
    </div>
@endif
