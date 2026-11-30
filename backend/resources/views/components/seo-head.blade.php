@props([
    'seo' => null,
])

@php
    $brandName = function_exists('brand_name') ? brand_name() : config('app.name', 'Marketplace');

    if (! ($seo instanceof \App\Support\SeoData)) {
        if (is_array($seo)) {
            $seo = \App\Support\SeoData::make(
                title: $seo['title'] ?? null,
                description: $seo['description'] ?? null,
                canonical: $seo['canonical'] ?? null,
                robots: $seo['robots'] ?? null,
                ogType: $seo['ogType'] ?? null,
                ogImage: $seo['ogImage'] ?? null,
                ogImageAlt: $seo['ogImageAlt'] ?? null,
            );
        } else {
            $seo = \App\Support\SeoData::make(
                title: is_string($seo) ? $seo : ($title ?? null)
            );
        }
    }

    $titleTag = $seo->formattedTitle($brandName);

    // Social crawlers ignore SVG: pages without a usable image of their own share the built-in brand image
    $isUsable = fn (?string $url) => filled($url) && ! str_ends_with(strtolower((string) parse_url($url, PHP_URL_PATH)), '.svg');
    $hasOwnImage = $isUsable($seo->ogImage);
    $ogImage = $hasOwnImage ? $seo->ogImage : url('/brand/og-image.jpg');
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
<meta name="robots" content="{{ \App\Support\SeoData::indexingAllowed() ? $seo->robots : 'noindex, nofollow' }}">

<!-- Open Graph -->
<meta property="og:type" content="{{ $seo->ogType }}">
<meta property="og:site_name" content="{{ $brandName }}">
<meta property="og:title" content="{{ $seo->title ?: $brandName }}">
@if (filled($seo->description))
<meta property="og:description" content="{{ $seo->description }}">
@endif
@if (filled($seo->canonical))
<meta property="og:url" content="{{ $seo->canonical }}">
@endif
<meta property="og:image" content="{{ $ogImage }}">
@if (filled($ogImageAlt))
<meta property="og:image:alt" content="{{ $ogImageAlt }}">
@endif
<meta name="twitter:card" content="summary_large_image">
