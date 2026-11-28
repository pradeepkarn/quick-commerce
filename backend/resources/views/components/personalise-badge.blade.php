{{-- Small "Personalise" tag for products made with the customer's names, date or photo (Product::isPersonalised()). --}}
@props([
    // card: over a product photo; inline: next to text (search suggestions, product page)
    'variant' => 'card',
])

<span data-test="personalise-badge" title="Add your names, date or photo"
      {{ $attributes->merge(['class' => 'inline-flex shrink-0 items-center gap-0.5 rounded-md font-semibold leading-none '.($variant === 'card'
          ? 'bg-white/90 px-1.5 py-1 text-[10px] text-amber-800 shadow-2xs ring-1 ring-amber-300 backdrop-blur-xs dark:bg-zinc-900/90 dark:text-amber-300 dark:ring-amber-700'
          : 'bg-amber-50 px-1.5 py-0.5 text-[10px] text-amber-800 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-800')]) }}>
    <svg class="size-2.5" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Z" /></svg>
    Personalise
</span>
