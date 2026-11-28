{{-- A soft cream box inside an email (order summaries, quoted reasons). "warning" gives it a coral edge. --}}
@props(['tone' => 'default'])

@php
    $edge = match ($tone) {
        'warning' => \App\Support\EmailTheme::CORAL,
        'success' => \App\Support\EmailTheme::LEAF,
        default => '#F1E6D0',
    };
@endphp

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 4px 0 20px;">
    <tr>
        <td style="background-color: {{ \App\Support\EmailTheme::PANEL }}; border: 1px solid #F1E6D0; border-left: 4px solid {{ $edge }}; border-radius: 10px; padding: 16px 18px; font-family: {!! \App\Support\EmailTheme::FONT !!}; font-size: 14px; line-height: 1.6; color: {{ \App\Support\EmailTheme::TEXT }};">
            {{ $slot }}
        </td>
    </tr>
</table>
