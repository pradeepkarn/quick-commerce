<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

{{-- Only account, auth and dashboard layouts use this head, so default to noindex and keep the page's own title. --}}
<x-seo-head :seo="$seo ?? \App\Support\SeoData::make(title: $title ?? null, robots: 'noindex, follow')" />

<x-brand.favicon :manifest="$manifest ?? '/site.webmanifest'" />

@include('partials.brand-fonts-preload')

@vite(['resources/css/app.css', 'resources/js/app.js'])
@include('partials.theme-script')
