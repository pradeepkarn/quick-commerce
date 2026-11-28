@props([
    'length',
    'limit',
])

{{-- Characters used against what Google shows; amber once past it --}}
<span {{ $attributes->class(['text-[11px]', 'text-amber-600 dark:text-amber-400' => $length > $limit, 'text-zinc-400' => $length <= $limit]) }}>
    {{ $length }} / {{ $limit }}
</span>
