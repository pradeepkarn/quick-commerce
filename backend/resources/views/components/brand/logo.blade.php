@use('App\Branding\BuiltInBrand')

@props([
    'area' => 'storefront',
    'isEmail' => false,
    'size' => 'md',
    'class' => '',
])

@php
    $lightUrl = brand_logo_url($area, dark: false, absolute: $isEmail);
    $darkUrl = $isEmail ? null : brand_logo_url($area, dark: true, absolute: false);
    $name = brand_name($area);
    $hasLogo = filled($lightUrl);

    $heightClass = match($size) {
        'sm' => 'h-6',
        'lg' => 'h-10',
        'xl' => 'h-12 md:h-[4.5rem]',
        'footer' => 'h-28 sm:h-32',
        'panel' => 'h-14',
        'sidebar' => 'h-12',
        default => 'h-8',
    };
@endphp

@if ($hasLogo)
    @if ($isEmail)
        <img src="{{ $lightUrl }}" alt="{{ brand_name() }}" style="max-height: 40px; width: auto; display: block;" />
    @elseif ($darkUrl && $darkUrl !== $lightUrl)
        <img src="{{ $lightUrl }}" alt="{{ $name }}" class="{{ $heightClass }} w-auto object-contain dark:hidden {{ $class }}" />
        {{-- Lazy: hidden in light mode, so most visitors never download it --}}
        <img src="{{ $darkUrl }}" alt="{{ $name }}" class="{{ $heightClass }} w-auto object-contain hidden dark:block {{ $class }}" loading="lazy" />
    @else
        <img src="{{ $lightUrl }}" alt="{{ $name }}" class="{{ $heightClass }} w-auto object-contain {{ $class }}" />
    @endif
@else
    {{-- Nothing uploaded: the built-in WaahShop logo (white version in dark mode). See App\Branding\BuiltInBrand. --}}
    @if ($isEmail)
        <img src="{{ url(BuiltInBrand::LOGO_EMAIL) }}" alt="{{ brand_name() }}" width="141" height="40" style="height: 40px; width: auto; display: block;" />
    @else
        <img src="{{ BuiltInBrand::LOGO }}" alt="{{ $name }}" width="{{ BuiltInBrand::LOGO_WIDTH }}" height="{{ BuiltInBrand::LOGO_HEIGHT }}" class="{{ $heightClass }} w-auto object-contain dark:hidden {{ $class }}" />
        <img src="{{ BuiltInBrand::LOGO_DARK }}" alt="{{ $name }}" width="{{ BuiltInBrand::LOGO_WIDTH }}" height="{{ BuiltInBrand::LOGO_HEIGHT }}" class="{{ $heightClass }} w-auto object-contain hidden dark:block {{ $class }}" loading="lazy" />
    @endif
@endif
