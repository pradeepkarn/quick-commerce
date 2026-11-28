@props([
    'seo' => null,
])

@php
    $brandName = function_exists('brand_name') ? brand_name() : config('app.name', 'Marketplace');

    if (! ($seo instanceof \App\SEO\SeoData)) {
        if (is_array($seo)) {
            $seo = \App\SEO\SeoData::make(
                title: $seo['title'] ?? null,
                description: $seo['description'] ?? null,
                canonical: $seo['canonical'] ?? null,
                robots: $seo['robots'] ?? null,
                ogType: $seo['ogType'] ?? null,
                ogImage: $seo['ogImage'] ?? null,
                ogImageAlt: $seo['ogImageAlt'] ?? null,
                schema: $seo['schema'] ?? [],
            );
        } else {
            $seo = \App\SEO\SeoData::make(
                title: is_string($seo) ? $seo : ($title ?? null)
            );
        }
    }

    $titleTag = $seo->formattedTitle($brandName);

    // Social crawlers ignore SVG. Pages without a usable image of their own share the default share image
    // (Admin → SEO), or else the built-in brand share image (logo on white, 1200×630) from branding/social.
    $isUsable = fn (?string $url) => filled($url) && ! str_ends_with(strtolower((string) parse_url($url, PHP_URL_PATH)), '.svg');
    $defaultShareImage = app(\App\SEO\Services\SeoSettingsService::class)->get()['default_og_image'] ?: url('/brand/og-image.jpg');
    $hasOwnImage = $isUsable($seo->ogImage);
    $hasLargeImage = $hasOwnImage || $isUsable($defaultShareImage);
    $ogImage = $hasOwnImage ? $seo->ogImage : ($defaultShareImage ?: (function_exists('brand_logo_url') ? brand_logo_url('storefront', absolute: true) : null));
    $hasImage = $isUsable($ogImage);
    $ogImageAlt = $hasOwnImage ? $seo->ogImageAlt : $brandName;
@endphp

<title>{{ $titleTag }}</title>

@if (filled($seo->description))
<meta name="description" content="{{ $seo->description }}">
@endif

@if (filled($seo->canonical))
<link rel="canonical" href="{{ $seo->canonical }}">
@endif

{{-- With indexing switched off (SEO_INDEXING=false, or not production) no page asks to be indexed --}}
<meta name="robots" content="{{ \App\SEO\SeoData::indexingAllowed() ? $seo->robots : 'noindex, nofollow' }}">

{{-- Search engine ownership checks (Admin → SEO) only look at the home page --}}
@if (request()->routeIs('home'))
@php($verification = app(\App\SEO\Services\SeoSettingsService::class)->get())
@if (filled($verification['google_verification']))
<meta name="google-site-verification" content="{{ $verification['google_verification'] }}">
@endif
@if (filled($verification['bing_verification']))
<meta name="msvalidate.01" content="{{ $verification['bing_verification'] }}">
@endif
@endif

<!-- Open Graph / Facebook -->
<meta property="og:type" content="{{ $seo->ogType }}">
<meta property="og:site_name" content="{{ $brandName }}">
<meta property="og:title" content="{{ $seo->title ?: $brandName }}">
@if (filled($seo->description))
<meta property="og:description" content="{{ $seo->description }}">
@endif
@if (filled($seo->canonical))
<meta property="og:url" content="{{ $seo->canonical }}">
@endif
@if ($hasImage)
<meta property="og:image" content="{{ $ogImage }}">
@if (filled($ogImageAlt))
<meta property="og:image:alt" content="{{ $ogImageAlt }}">
@endif
@endif

<!-- Twitter -->
<meta name="twitter:card" content="{{ $hasLargeImage ? 'summary_large_image' : 'summary' }}">
<meta name="twitter:title" content="{{ $seo->title ?: $brandName }}">
@if (filled($seo->description))
<meta name="twitter:description" content="{{ $seo->description }}">
@endif
@if ($hasImage)
<meta name="twitter:image" content="{{ $ogImage }}">
@endif

@foreach ($seo->schema as $graph)
<script type="application/ld+json">{!! \App\SEO\Schema\JsonLd::encode($graph) !!}</script>
@endforeach
