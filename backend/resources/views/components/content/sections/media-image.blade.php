@props([
    'media' => null,
    // Optional phone version: one <picture> picks it below the sm breakpoint, so only one image downloads
    'mobile' => null,
    'class' => '',
    'loading' => 'lazy',
    'alt' => null,
    // How wide the image shows (the <img> sizes attribute). With it, the browser picks a smaller WebP copy
    // when one exists (ContentMediaResizer); without it, the full image is used as before.
    'sizes' => null,
])

@php
    $mobile = ($mobile && $media && $mobile->url !== $media->url) ? $mobile : null;
@endphp

@if ($media)
    <picture>
        @if ($mobile)
            @if (! empty($mobile->webpSrcset))
                <source media="(max-width: 639px)" srcset="{{ $mobile->webpSrcset }}" sizes="100vw" type="image/webp" @if ($mobile->width > 0) width="{{ $mobile->width }}" height="{{ $mobile->height }}" @endif>
            @elseif (! empty($mobile->webpUrl))
                <source media="(max-width: 639px)" srcset="{{ $mobile->webpUrl }}" type="image/webp" @if ($mobile->width > 0) width="{{ $mobile->width }}" height="{{ $mobile->height }}" @endif>
            @endif
            <source media="(max-width: 639px)" srcset="{{ $mobile->url }}" @if ($mobile->width > 0) width="{{ $mobile->width }}" height="{{ $mobile->height }}" @endif>
        @endif
        @if ($sizes && ! empty($media->webpSrcset))
            <source srcset="{{ $media->webpSrcset }}" sizes="{{ $sizes }}" type="image/webp">
        @elseif (! empty($media->webpUrl))
            <source srcset="{{ $media->webpUrl }}" type="image/webp">
        @endif
        <img
            src="{{ $media->url }}"
            alt="{{ $alt ?? $media->alt }}"
            @if ($media->width > 0) width="{{ $media->width }}" @endif
            @if ($media->height > 0) height="{{ $media->height }}" @endif
            loading="{{ $loading }}"
            {{-- Only the first visible banner on a page is eager: it is the page's main image, so fetch it first --}}
            @if ($loading === 'eager') fetchpriority="high" @endif
            decoding="{{ $loading === 'eager' ? 'sync' : 'async' }}"
            {{ $attributes->merge(['class' => $class]) }}
        />
    </picture>
@endif
