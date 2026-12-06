@props(['manifest' => '/site.webmanifest'])
@php
    $faviconUrl = brand_favicon_url();
    $isCustom = ! str_ends_with($faviconUrl, '/favicon.ico');
@endphp

@if ($isCustom)
    <link rel="icon" href="{{ $faviconUrl }}">
@else
    {{-- Built-in WaahShop icons (white W on purple) --}}
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="icon" href="/favicon-16.png" type="image/png" sizes="16x16">
@endif
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<link rel="manifest" href="{{ $manifest }}">
<meta name="theme-color" content="#6C2BD9">
