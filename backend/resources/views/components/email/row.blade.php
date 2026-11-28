{{-- One "label ... amount" line of a money summary in an email (a table row, so every mail app lines it up). --}}
@props(['label', 'tone' => null, 'strong' => false, 'divider' => false])

@php
    $color = match ($tone) {
        'saving' => \App\Support\EmailTheme::LEAF_TEXT,
        default => \App\Support\EmailTheme::TEXT,
    };
    $weight = $strong ? '700' : '400';
    $border = $divider ? 'border-top: 1px dashed #E4D6BA; padding-top: 8px;' : '';
@endphp

<tr>
    <td style="padding: 3px 0; font-size: {{ $strong ? '15px' : '14px' }}; color: {{ $color }}; font-weight: {{ $weight }}; {{ $border }}">{{ $label }}</td>
    <td align="right" style="padding: 3px 0; font-size: {{ $strong ? '15px' : '14px' }}; color: {{ $color }}; font-weight: {{ $weight }}; white-space: nowrap; {{ $border }}">{{ $slot }}</td>
</tr>
