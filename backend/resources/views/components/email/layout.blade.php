{{--
    The one layout every email uses (docs/brand-theme.md): cream page, a thin stripe in the logo's colours, the logo on
    a white card, forest-green headings and buttons, and a short footer. Tables and inline styles so it looks the same
    in Gmail, Outlook and phone mail apps.

    <x-email.layout title="Order confirmed" preheader="Short line shown in the inbox list">
        <x-email.heading>Thank you for your order!</x-email.heading>
        <p>...</p>
        <x-email.button :href="$url">Track your order</x-email.button>
    </x-email.layout>
--}}
@props([
    'title' => null,
    // The grey line inbox apps show after the subject
    'preheader' => null,
    // customer | seller | admin: which help link the footer offers
    'audience' => 'customer',
])

@php
    $green = \App\Support\EmailTheme::GREEN;
    $cream = \App\Support\EmailTheme::CREAM;
    $text = \App\Support\EmailTheme::TEXT;
    $muted = \App\Support\EmailTheme::MUTED;
    $font = \App\Support\EmailTheme::FONT;
    $helpUrl = match ($audience) {
        'seller' => route('seller.dashboard'),
        'admin' => route('admin.dashboard'),
        default => route('support.index'),
    };
    $helpLabel = match ($audience) {
        'seller' => 'Seller Center',
        'admin' => 'Admin panel',
        default => 'Help & support',
    };
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{{ $title ?? brand_name() }}</title>
    <style>
        .kh-content h1, .kh-content h2 { font-family: {!! \App\Support\EmailTheme::HEADING_FONT !!}; color: {{ $green }}; font-weight: 800; line-height: 1.3; margin: 0 0 12px; }
        .kh-content h1 { font-size: 22px; }
        .kh-content h2 { font-size: 20px; }
        .kh-content p { margin: 0 0 14px; }
        .kh-content ul { margin: 0 0 14px; padding-left: 20px; }
        .kh-content li { margin: 0 0 4px; }
        .kh-content a { color: {{ $green }}; }
        .kh-content strong { color: {{ $green }}; }
        @media only screen and (max-width: 620px) {
            .kh-card { padding: 24px 20px !important; }
            .kh-outer { padding: 16px 8px !important; }
        }
    </style>
</head>
<body style="margin: 0; padding: 0; background-color: {{ $cream }}; -webkit-text-size-adjust: 100%;">
    @if ($preheader)
        <div style="display: none; max-height: 0; overflow: hidden; mso-hide: all; font-size: 1px; line-height: 1px; color: {{ $cream }};">{{ $preheader }}&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;</div>
    @endif
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: {{ $cream }};">
        <tr>
            <td align="center" class="kh-outer" style="padding: 28px 12px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 600px;">
                    {{-- The logo's four petal colours --}}
                    <tr>
                        <td style="padding: 0; font-size: 0; line-height: 0;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td height="5" style="height: 5px; background-color: {{ \App\Support\EmailTheme::YELLOW }}; border-radius: 12px 0 0 0;"></td>
                                    <td height="5" style="height: 5px; background-color: {{ \App\Support\EmailTheme::CORAL }};"></td>
                                    <td height="5" style="height: 5px; background-color: {{ \App\Support\EmailTheme::LEAF }};"></td>
                                    <td height="5" style="height: 5px; background-color: {{ \App\Support\EmailTheme::SKY }}; border-radius: 0 12px 0 0;"></td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td class="kh-card kh-content" style="background-color: #ffffff; border: 1px solid #F1E6D0; border-top: 0; border-radius: 0 0 14px 14px; padding: 32px 36px; font-family: {!! $font !!}; font-size: 15px; line-height: 1.6; color: {{ $text }};">
                            <div style="text-align: center; margin: 0 0 24px;">
                                <a href="{{ url('/') }}" style="display: inline-block; text-decoration: none;">
                                    <x-brand.logo area="email" isEmail="true" />
                                </a>
                            </div>
                            {{ $slot }}
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="padding: 20px 16px 8px; font-family: {!! $font !!}; font-size: 12px; line-height: 1.6; color: {{ $muted }};">
                            <a href="{{ url('/') }}" style="color: {{ $green }}; font-weight: 700; text-decoration: none;">{{ parse_url(url('/'), PHP_URL_HOST) }}</a>
                            &nbsp;·&nbsp;
                            <a href="{{ $helpUrl }}" style="color: {{ $green }}; text-decoration: none;">{{ $helpLabel }}</a>
                            <br>
                            © {{ date('Y') }} {{ brand_name() }}. Toys, baby gifts and personalised lamps.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
