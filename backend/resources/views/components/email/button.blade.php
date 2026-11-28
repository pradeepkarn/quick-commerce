{{-- A brand button for emails: forest green (default) or sunshine yellow ("highlight"). Table-based for Outlook. --}}
@props(['href', 'variant' => 'primary', 'align' => 'left'])

@php
    $bg = $variant === 'highlight' ? \App\Support\EmailTheme::YELLOW : \App\Support\EmailTheme::GREEN;
    $fg = $variant === 'highlight' ? \App\Support\EmailTheme::GREEN : '#ffffff';
@endphp

<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="{{ $align }}" style="margin: 8px 0 20px;">
    <tr>
        <td align="center" bgcolor="{{ $bg }}" style="border-radius: 10px; background-color: {{ $bg }};">
            <a href="{{ $href }}" target="_blank" style="display: inline-block; padding: 12px 24px; font-family: {!! \App\Support\EmailTheme::FONT !!}; font-size: 15px; font-weight: 700; line-height: 1.2; color: {{ $fg }}; text-decoration: none; border-radius: 10px;">{{ $slot }}</a>
        </td>
    </tr>
</table>
<div style="clear: both; line-height: 0; font-size: 0;">&nbsp;</div>
