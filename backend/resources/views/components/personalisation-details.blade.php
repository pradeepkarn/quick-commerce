@props([
    'personalisation' => null,
    'compact' => false,
])

{{-- A made-to-order item's details as the customer gave them: text, a formatted date, a photo through a signed link --}}
@php($rows = app(\App\Personalisation\PersonalisationService::class)->display(is_array($personalisation) ? $personalisation : null))
@if ($rows !== [])
    <div {{ $attributes->class(['rounded-lg border border-amber-200 bg-amber-50/70 dark:border-amber-900/50 dark:bg-amber-950/20', 'p-2' => $compact, 'p-3' => ! $compact]) }} data-test="personalisation-details">
        <p class="text-[10px] font-bold uppercase tracking-wide text-amber-800 dark:text-amber-300">Personalisation</p>
        <dl class="mt-1 space-y-0.5 text-xs">
            @foreach ($rows as $row)
                <div class="flex flex-wrap gap-x-1.5">
                    <dt class="text-zinc-500 dark:text-zinc-400">{{ $row['label'] }}:</dt>
                    <dd class="font-semibold text-zinc-900 break-words dark:text-zinc-100">
                        @if ($row['type'] === 'photo')
                            @if ($row['url'])
                                <a href="{{ $row['url'] }}" target="_blank" rel="noopener" class="text-sky-700 underline hover:text-sky-800 dark:text-sky-400">View photo</a>
                            @else
                                <span class="font-normal text-zinc-500">photo missing</span>
                            @endif
                        @else
                            {{ $row['text'] }}
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
    </div>
@endif
