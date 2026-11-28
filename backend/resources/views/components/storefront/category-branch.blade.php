{{--
    One category in the product list's category tree, any depth (pages::storefront.product-index).
    Desktop: a category opens when the shopper is inside it (or, with nothing chosen, the top level shows its
    sub-categories); product types are listed where they live. Mobile: the whole tree, picked into the draft filters.
--}}
@props([
    // ['name', 'slug', 'children' => [...], 'verticals' => [['name', 'slug'], ...]]
    'node',
    'depth' => 0,
    // Slugs of the chosen category and its parents (or the chosen type's category and its parents)
    'path' => [],
    'category' => '',
    'vertical' => '',
    'mobile' => false,
])

@php
    $onPath = in_array($node['slug'], $path, true);
    $chosen = $category === $node['slug'] && $vertical === '';
    $hasInside = $node['children'] !== [] || $node['verticals'] !== [];
    $open = $mobile || $onPath || ($path === [] && $depth === 0);
@endphp

<li @class(['space-y-1' => $depth === 0])>
    @if ($mobile)
        <button type="button" x-on:click="pickCategory(@js($node['slug']))"
                x-bind:class="draft.category === @js($node['slug']) && ! draft.vertical ? 'text-amber-600 dark:text-amber-400' : '{{ $depth === 0 ? 'text-zinc-900 dark:text-zinc-100' : 'text-zinc-700 dark:text-zinc-300' }}'"
                @class(['w-full py-1.5 text-left', 'font-semibold' => $depth === 0, 'font-medium' => $depth > 0])>
            {{ $node['name'] }}
        </button>
    @else
        <button type="button" wire:click="setCategory('{{ $node['slug'] }}')" data-test="sidebar-category"
                @class([
                    'flex w-full items-center justify-between gap-2 text-left',
                    'font-medium' => $depth === 0,
                    'py-0.5 text-xs' => $depth > 0,
                    'text-amber-600 dark:text-amber-400 font-semibold' => $chosen,
                    'text-zinc-700 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-zinc-100' => ! $chosen && $depth === 0,
                    'text-zinc-600 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100' => ! $chosen && $depth > 0,
                ])>
            <span>{{ $node['name'] }}</span>
            @if ($hasInside)
                <svg @class(['h-3.5 w-3.5 shrink-0 opacity-60 transition', '-rotate-90' => ! $open]) fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                </svg>
            @endif
        </button>
    @endif

    @if ($open && $hasInside && $depth < 6)
        <ul @class(['mt-1 space-y-1 border-l border-zinc-200 pl-3 dark:border-zinc-800', 'text-xs' => ! $mobile, 'space-y-0.5' => $mobile])>
            @foreach ($node['children'] as $child)
                <x-storefront.category-branch :node="$child" :depth="$depth + 1" :path="$path" :category="$category" :vertical="$vertical" :mobile="$mobile" />
            @endforeach

            {{-- Product types live in the last category of a branch; at the top level only once the shopper is inside it --}}
            @if ($mobile || $onPath || $depth > 0)
                @foreach ($node['verticals'] as $v)
                    <li>
                        @if ($mobile)
                            <button type="button" x-on:click="pickVertical(@js($v['slug']))"
                                    x-bind:class="draft.vertical === @js($v['slug']) ? 'font-semibold text-amber-600 dark:text-amber-400' : 'text-zinc-600 dark:text-zinc-400'"
                                    class="block w-full py-1.5 text-left">
                                {{ $v['name'] }}
                            </button>
                        @else
                            <button type="button" wire:click="setVertical('{{ $v['slug'] }}')" data-test="sidebar-vertical"
                                    @class([
                                        'w-full py-0.5 text-left',
                                        'font-semibold text-amber-600 dark:text-amber-400' => $vertical === $v['slug'],
                                        'text-zinc-500 hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-200' => $vertical !== $v['slug'],
                                    ])>
                                {{ $v['name'] }}
                            </button>
                        @endif
                    </li>
                @endforeach
            @endif
        </ul>
    @endif
</li>
