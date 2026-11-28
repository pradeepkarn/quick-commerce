{{-- Small text in an email: "muted" (grey fine print) or "alert" (coral, for security warnings). --}}
@props(['tone' => 'muted'])

@php
    $style = $tone === 'alert'
        ? 'color: '.\App\Support\EmailTheme::CORAL_TEXT.'; font-weight: 700; font-size: 14px;'
        : 'color: '.\App\Support\EmailTheme::MUTED.'; font-size: 12px;';
@endphp

<p style="margin: 0 0 10px; line-height: 1.5; {{ $style }}">{{ $slot }}</p>
