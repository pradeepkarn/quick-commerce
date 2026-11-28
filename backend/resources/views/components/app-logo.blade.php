@props([
    'sidebar' => false,
])

{{-- Starter-kit logo slot, now the Khilauna logo (uploaded one, or the built-in wordmark) --}}
<a {{ $attributes->merge(['class' => 'flex items-center']) }} aria-label="{{ brand_name() }}">
    <x-brand.logo area="customer" />
</a>
