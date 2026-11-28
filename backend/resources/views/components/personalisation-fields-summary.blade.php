@props([
    'personalisation' => null,
    'title' => 'Customers are asked',
])

{{-- What a made-to-order product asks customers for, for staff and sellers to read --}}
@php
    $fields = app(\App\Personalisation\PersonalisationService::class)->fieldsFor(
        (new \App\Models\Product)->forceFill(['personalisation' => is_array($personalisation) ? $personalisation : null])
    );
    $rules = app(\App\Personalisation\PersonalisationRules::class);
@endphp
@if ($fields !== [])
    <div {{ $attributes->class('rounded-lg border border-amber-200 bg-amber-50/70 p-3 dark:border-amber-900/50 dark:bg-amber-950/20') }} data-test="personalisation-fields-summary">
        <p class="text-[10px] font-bold uppercase tracking-wide text-amber-800 dark:text-amber-300">{{ $title }}</p>
        <ul class="mt-1 space-y-1 text-xs text-zinc-800 dark:text-zinc-200">
            @foreach ($fields as $field)
                @php($flag = $rules->blockedKind(implode(' ', [$field['label'], $field['help'] ?? '', $field['placeholder'] ?? ''])))
                <li>
                    <span class="font-semibold">{{ $field['label'] }}</span>
                    <span class="text-zinc-500">· {{ \App\Personalisation\PersonalisationRules::TYPES[$field['type']] }}{{ $field['required'] ? ', required' : ', optional' }}{{ isset($field['max']) && $field['type'] === 'text' ? ', up to '.$field['max'].' characters' : '' }}</span>
                    @if (filled($field['help'] ?? null))
                        <span class="block text-[11px] text-zinc-500">Hint: {{ $field['help'] }}</span>
                    @endif
                    @if ($flag)
                        <span class="block text-[11px] font-semibold text-red-600 dark:text-red-400">Asks for {{ $flag }}: not allowed</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif
