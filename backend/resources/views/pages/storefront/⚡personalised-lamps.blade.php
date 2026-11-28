<?php

use App\Catalog\Services\HomeFocus;
use App\Content\Models\PersonalisedPageSetting;
use App\Content\Services\ContentMediaResizer;
use Illuminate\Support\Facades\Storage;
use App\Enums\ProductImageStatus;
use App\Models\Product;
use App\Reviews\Services\ReviewSummaryService;
use App\SEO\Enums\SeoSubjectType;
use App\SEO\Schema\BreadcrumbSchema;
use App\SEO\SeoData;
use App\SEO\Services\SeoDefaults;
use App\SEO\Services\SeoResolver;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Personalised LED acrylic lamps": a story page that shows customers how personalisation works and what they can
 * order here. Everything it shows comes from the live catalogue (HomeFocus: lamps on sale, the "personalised"
 * collection and each product's own personalisation fields), and every promise is something the site does today:
 * no delivery times, preview proofs or return terms are claimed.
 */
new #[Layout('layouts.storefront')] class extends Component {
    public const FAQ = [
        ['q' => 'What can I put on a personalised lamp?', 'a' => 'Each design says what it takes: names or a short message, a date, and on photo designs one photo. You fill them in on the product page before you add it to your cart.'],
        ['q' => 'Which photo works best?', 'a' => 'A clear, well-lit photo where the faces are easy to see, without heavy filters. JPG, PNG or WebP, up to 8 MB. The seller turns it into fine line art that is engraved into the clear acrylic.'],
        ['q' => 'Will my lamp look exactly like the product photo?', 'a' => 'The design and frame follow the product photos. The engraved part is made from your own photo and words, so the faces, names and date are yours.'],
        ['q' => 'What colour is the light?', 'a' => 'Most of our lamps glow warm white. Some designs change colour; each product says which it is.'],
        ['q' => 'Can I check the spelling before it is made?', 'a' => 'The lamp is made exactly as you type it, so check names and dates carefully before you place the order. Your details show again in your cart, so you can check them before you pay.'],
        ['q' => 'Will a seller ask for my phone number or bank details?', 'a' => 'No. Sellers may ask only for what goes on the lamp. Khilauna never lets a product ask for phone numbers, addresses, ID, bank, card or UPI details, and blocks them if typed by mistake.'],
    ];

    /**
     * Lamps on sale that customers personalise, newest first, with what a product card shows.
     *
     * @return Collection<int, Product>
     */
    #[Computed]
    public function lamps(): Collection
    {
        $ids = $this->personalisedOnSale()->pluck('id')->all();
        if ($ids === []) {
            return collect();
        }

        $lamps = Product::query()
            ->whereIn('id', $ids)
            ->with([
                'brand',
                'images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderByDesc('is_primary')->orderBy('sort_order'),
                'buyBoxListing.sellerProfile',
                'buyBoxListing.variant',
            ])
            ->orderByDesc('in_stock')
            ->orderByDesc('id')
            ->get();

        // Baby and kids lamps lead the page while the admin's focus is "baby" (stable: in stock and newest within each)
        if ($this->settings->focus === 'baby') {
            $lamps = $lamps->sortBy(fn (Product $p) => PersonalisedPageSetting::isBabyLamp($p->title, $p->personalisation['fields'] ?? []) ? 0 : 1, SORT_REGULAR)->values();
        }

        return $lamps->take(12)->values();
    }

    #[Computed]
    public function settings(): PersonalisedPageSetting
    {
        return PersonalisedPageSetting::current();
    }

    /**
     * Each picture slot: the admin's chosen picture, or else a lamp photo (a different lamp per slot where possible).
     *
     * @return array<string, array{src: string, srcset: string|null, alt: string}|null>
     */
    #[Computed]
    public function pictureSlots(): array
    {
        $chosen = $this->settings->media();
        $pics = $this->pictures;
        $slots = [];
        $used = [];
        $slotWords = PersonalisedPageSetting::SLOT_WORDS;
        if ($this->settings->focus === 'baby') {
            $slotWords['hero'] = $slotWords['gift_baby'];
        }
        // Slots that want a particular kind of lamp pick first, so a baby lamp is not used up elsewhere
        $order = ['hero', 'gift_baby', 'gift_anniversary', 'gift_love', 'gift_birthday', 'art', 'what'];
        foreach ($order as $i => $slot) {
            $media = $chosen->get($slot);
            $pick = null;
            if ($media === null && $pics !== []) {
                // A lamp whose title fits the slot ("A new baby" shows a baby lamp), not used yet; else the next unused
                $words = $slotWords[$slot] ?? [];
                $fits = fn (array $p) => $words !== [] && preg_match('/(?<![a-z])('.implode('|', $words).')(?![a-z])/i', $p['title']) === 1;
                $keys = array_keys($pics);
                $index = collect($keys)->first(fn ($k) => ! isset($used[$k]) && $fits($pics[$k]))
                    ?? collect($keys)->first(fn ($k) => ! isset($used[$k]))
                    ?? $i % count($pics);
                $used[$index] = true;
                $pick = $pics[$index];
            }
            if ($media !== null) {
                $widths = ContentMediaResizer::widthsOf($media);
                $slots[$slot] = [
                    'src' => $media->webpUrl() ?? $media->url(),
                    'srcset' => $widths === [] ? null : collect($widths)->map(fn (int $w) => Storage::disk($media->disk)->url(ContentMediaResizer::resizedPath($media->path, $w)).' '.$w.'w')->implode(', '),
                    'alt' => (string) $media->alt_text,
                ];
            } elseif ($pick !== null) {
                $slots[$slot] = ['src' => $pick['image']->url(1280), 'srcset' => $pick['image']->srcset(), 'alt' => $pick['title']];
            } else {
                $slots[$slot] = null;
            }
        }

        return $slots;
    }

    /**
     * The story's pictures: the first photo of different personalised lamps, so no picture repeats.
     *
     * @return list<array{image: \App\Models\ProductImage, title: string}>
     */
    #[Computed]
    public function pictures(): array
    {
        return $this->lamps
            ->filter(fn (Product $p) => $p->images->isNotEmpty())
            ->map(fn (Product $p) => ['image' => $p->images->first(), 'title' => $p->title])
            ->values()
            ->all();
    }

    /**
     * Live numbers for the story: how many designs take each kind of detail, and the lamps' sizes and lights.
     *
     * @return array{designs: int, photo: int, names: int, date: int, lamps: int, colour: int, min_cm: float|null, max_cm: float|null}
     */
    #[Computed]
    public function facts(): array
    {
        $focus = app(HomeFocus::class);
        $onSale = $this->lampsOnSale();
        $personal = $this->personalisedOnSale();
        $has = fn (string $type) => $personal->filter(fn (Product $p) => collect($p->personalisation['fields'])->contains('type', $type))->count();

        $sizes = $onSale->map(fn (Product $p) => preg_match('/(\d+(?:\.\d+)?)\s*cm\b/i', $p->title, $m) ? (float) $m[1] : null)->filter();

        return [
            'designs' => $personal->count(),
            'photo' => $has('photo'),
            'names' => $has('text'),
            'date' => $has('date'),
            'lamps' => $onSale->count(),
            'colour' => count($focus->idsFor('colour-changing') ?? []),
            'min_cm' => $sizes->min(),
            'max_cm' => $sizes->max(),
        ];
    }

    /**
     * Every lamp on sale (HomeFocus's rule: approved, on a live listing, called a lamp or light).
     *
     * @return Collection<int, Product>
     */
    #[Computed]
    public function lampsOnSale(): Collection
    {
        return app(HomeFocus::class)->onSale()->get(['products.id', 'products.title', 'products.personalisation']);
    }

    /**
     * Lamps on sale that ask the customer for names, a date or a photo.
     *
     * @return Collection<int, Product>
     */
    public function personalisedOnSale(): Collection
    {
        return $this->lampsOnSale->filter(fn (Product $p) => ! empty($p->personalisation['fields'] ?? null))->values();
    }

    #[Computed]
    public function summaries(): Collection
    {
        return config('reviews.enabled', true)
            ? app(ReviewSummaryService::class)->getSummariesForProducts($this->lamps->pluck('id')->all())
            : collect();
    }

    /**
     * @return list<array{name: string, url: string}>
     */
    public function breadcrumbs(): array
    {
        return [
            ['name' => 'Home', 'url' => route('home')],
            ['name' => 'Personalised LED lamps', 'url' => route('personalised-lamps')],
        ];
    }

    public function seo(): SeoData
    {
        $defaults = app(SeoDefaults::class)->route('personalised-lamps');
        $hero = $this->pictureSlots['hero'] ?? null;

        $faq = [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => array_map(fn (array $item) => [
                '@type' => 'Question',
                'name' => $item['q'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['a']],
            ], self::FAQ),
        ];

        // The designs on the page, for search engines (each links to its own product page with the full offer)
        $list = [
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'name' => 'Personalised LED acrylic lamps',
            'itemListElement' => $this->lamps->values()->map(function (Product $p, int $i) {
                $upid = $p->buyBoxListing?->variant?->upid;

                return $upid ? ['@type' => 'ListItem', 'position' => $i + 1, 'url' => route('product.show', ['slug' => $p->slug, 'upid' => $upid]), 'name' => $p->title] : null;
            })->filter()->values()->all(),
        ];

        return app(SeoResolver::class)->apply(SeoSubjectType::Route, 'personalised-lamps', SeoData::make(
            title: $defaults['title'],
            description: $defaults['description'],
            canonical: route('personalised-lamps'),
            robots: 'index, follow, max-image-preview:large',
            ogType: 'article',
            ogImage: $hero['src'] ?? null,
            ogImageAlt: $hero ? ($hero['alt'] ?: 'Personalised LED acrylic lamp') : null,
            schema: array_values(array_filter([
                BreadcrumbSchema::build($this->breadcrumbs()),
                $faq,
                $list['itemListElement'] !== [] ? $list : null,
            ])),
        ));
    }
}; ?>

@php
    $pictureFor = $this->pictureSlots;
    $facts = $this->facts;
    $shopUrl = route('products.index', ['collection' => 'personalised']);
    // Fade-up on scroll (Livewire's Alpine has the intersect plugin); visible without JavaScript too
    $reveal = 'x-data="{ shown: false }" x-intersect.once.margin.-60px="shown = true" :class="shown ? \'opacity-100 translate-y-0 transition duration-700 ease-out\' : \'opacity-0 translate-y-6 transition duration-700 ease-out\'"';
@endphp

<div class="pb-16" data-test="personalised-lamps-page"
     x-data="{ progress: 0 }"
     @scroll.window.throttle.50ms="progress = Math.min(100, Math.round(window.scrollY / Math.max(1, document.documentElement.scrollHeight - window.innerHeight) * 100))">
    {{-- Reading progress --}}
    <div class="fixed inset-x-0 top-0 z-40 h-1 bg-transparent" aria-hidden="true">
        <div class="h-full bg-gradient-to-r from-amber-400 to-amber-600 transition-[width] duration-150" :style="`width: ${progress}%`"></div>
    </div>

    <nav aria-label="Breadcrumb" class="max-w-6xl mx-auto px-4 pt-4 text-xs text-zinc-500 sm:px-6 lg:px-8 dark:text-zinc-400">
        <ol class="flex items-center gap-1.5">
            @foreach ($this->breadcrumbs() as $i => $crumb)
                <li class="flex items-center gap-1.5">
                    @if ($i > 0) <span aria-hidden="true">/</span> @endif
                    @if ($loop->last)
                        <span aria-current="page" class="font-medium text-zinc-700 dark:text-zinc-300">{{ $crumb['name'] }}</span>
                    @else
                        <a href="{{ $crumb['url'] }}" wire:navigate class="hover:text-amber-600">{{ $crumb['name'] }}</a>
                    @endif
                </li>
            @endforeach
        </ol>
    </nav>

    {{-- Hero --}}
    <header class="relative mt-4 overflow-hidden bg-zinc-950 text-white">
        @if ($hero = $pictureFor['hero'])
            <img src="{{ $hero['src'] }}" @if ($hero['srcset']) srcset="{{ $hero['srcset'] }}" sizes="100vw" @endif data-test="slot-hero"
                 alt="" fetchpriority="high" class="absolute inset-0 h-full w-full object-cover opacity-45" />
        @endif
        <div class="absolute inset-0 bg-gradient-to-b from-zinc-950/30 via-zinc-950/60 to-zinc-950"></div>
        <div class="relative max-w-6xl mx-auto px-4 py-20 sm:px-6 sm:py-28 lg:px-8">
            <p class="text-xs font-bold uppercase tracking-[0.2em] text-amber-300">Personalised LED acrylic lamps</p>
            <h1 class="mt-3 max-w-3xl text-4xl font-black leading-[1.05] tracking-tight sm:text-6xl">
                Your moment,<br><span class="text-amber-300">made to glow.</span>
            </h1>
            <p class="mt-5 max-w-xl text-base text-zinc-200 sm:text-lg">
                A clear acrylic panel, your photo turned into fine line art, your names and your date, lit from below by an LED base.
                Here is how it works, and what you can make on {{ brand_name() }}.
            </p>
            <div class="mt-8 flex flex-wrap gap-3">
                <a href="{{ $shopUrl }}" wire:navigate class="rounded-xl bg-amber-500 px-6 py-3 text-sm font-bold text-zinc-950 shadow-lg transition hover:bg-amber-400" data-test="hero-shop">
                    See personalised lamps
                </a>
                <a href="#how-it-works" class="rounded-xl border border-white/30 px-6 py-3 text-sm font-bold text-white transition hover:bg-white/10">How it works ↓</a>
            </div>
            @if ($facts['designs'] > 0)
                <dl class="mt-12 grid max-w-2xl grid-cols-3 gap-4 border-t border-white/15 pt-6 text-center sm:text-left" data-test="hero-facts">
                    <div><dt class="text-[11px] uppercase tracking-wider text-zinc-400">Designs to personalise</dt><dd class="mt-1 text-2xl font-black text-amber-300">{{ $facts['designs'] }}</dd></div>
                    @if ($facts['photo'] > 0)
                        <div><dt class="text-[11px] uppercase tracking-wider text-zinc-400">Take your photo</dt><dd class="mt-1 text-2xl font-black text-amber-300">{{ $facts['photo'] }}</dd></div>
                    @endif
                    @if ($facts['min_cm'] && $facts['max_cm'])
                        <div><dt class="text-[11px] uppercase tracking-wider text-zinc-400">Sizes</dt><dd class="mt-1 text-2xl font-black text-amber-300">{{ rtrim(rtrim(number_format($facts['min_cm'], 1), '0'), '.') }}–{{ rtrim(rtrim(number_format($facts['max_cm'], 1), '0'), '.') }} cm</dd></div>
                    @endif
                </dl>
            @endif
        </div>
    </header>

    <div class="max-w-6xl mx-auto space-y-20 px-4 pt-16 sm:space-y-28 sm:px-6 sm:pt-24 lg:px-8">
        {{-- Chapter 1: what it is --}}
        <section aria-labelledby="ch-what" class="grid items-center gap-8 md:grid-cols-2 md:gap-14" {!! $reveal !!}>
            <div>
                <p class="text-xs font-bold uppercase tracking-[0.2em] text-amber-600 dark:text-amber-400">Chapter 1</p>
                <h2 id="ch-what" class="mt-2 text-2xl font-black tracking-tight text-zinc-900 sm:text-4xl dark:text-white">What is a personalised acrylic lamp?</h2>
                <p class="mt-4 text-zinc-600 dark:text-zinc-300">
                    It is a thin, crystal-clear acrylic panel standing in an LED base. The design is engraved into the panel, so when the base lights up,
                    every engraved line catches the light and glows, while the rest stays see-through.
                </p>
                <p class="mt-3 text-zinc-600 dark:text-zinc-300">
                    On a personalised lamp, the engraving is made for you: a couple's photo inside a heart, a baby's first picture, your names and the date
                    that matters. Switched off, it is a clear keepsake; switched on, it becomes a soft night light.
                </p>
            </div>
            @if ($p = $pictureFor['what'])
                <figure class="relative">
                    <div class="absolute -inset-4 rounded-[2rem] bg-amber-400/20 blur-2xl" aria-hidden="true"></div>
                    <img src="{{ $p['src'] }}" @if ($p['srcset']) srcset="{{ $p['srcset'] }}" sizes="(min-width: 768px) 520px, 100vw" @endif
                         alt="{{ $p['alt'] }}" loading="lazy" decoding="async" class="relative aspect-square w-full rounded-3xl object-cover shadow-xl" />
                </figure>
            @endif
        </section>

        {{-- Chapter 2: how it works --}}
        <section id="how-it-works" aria-labelledby="ch-how" class="scroll-mt-20" {!! $reveal !!}>
            <p class="text-xs font-bold uppercase tracking-[0.2em] text-amber-600 dark:text-amber-400">Chapter 2</p>
            <h2 id="ch-how" class="mt-2 text-2xl font-black tracking-tight text-zinc-900 sm:text-4xl dark:text-white">From your phone to your bedside, in four steps</h2>
            <ol class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    ['Pick a design', 'Choose the shape and style you love: hearts, frames, couple, baby or name designs.'],
                    ['Add your details', 'On the product page, type the names, pick the date and upload your photo, exactly as you want them.'],
                    ['It is made for you', 'The seller turns your photo into fine line art and engraves it, with your words, into the acrylic.'],
                    ['Switch it on', 'Your lamp arrives with its LED base. Switch it on, and your moment glows.'],
                ] as $n => [$title, $text])
                    <li class="relative overflow-hidden rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                        <span class="absolute -right-2 -top-6 text-8xl font-black text-amber-500/10" aria-hidden="true">{{ $n + 1 }}</span>
                        <span class="flex size-9 items-center justify-center rounded-full bg-amber-500 text-sm font-black text-zinc-950">{{ $n + 1 }}</span>
                        <h3 class="mt-4 font-bold text-zinc-900 dark:text-white">{{ $title }}</h3>
                        <p class="mt-1.5 text-sm text-zinc-600 dark:text-zinc-400">{{ $text }}</p>
                    </li>
                @endforeach
            </ol>
        </section>

        {{-- Chapter 3: what you can add --}}
        <section aria-labelledby="ch-add" class="rounded-3xl bg-zinc-950 p-6 text-white sm:p-12" {!! $reveal !!}>
            <p class="text-xs font-bold uppercase tracking-[0.2em] text-amber-300">Chapter 3</p>
            <h2 id="ch-add" class="mt-2 text-2xl font-black tracking-tight sm:text-4xl">What you can put on it</h2>
            <p class="mt-3 max-w-2xl text-zinc-300">Every design tells you what it takes. Here is what our lamps ask for today.</p>
            <div class="mt-8 grid gap-4 md:grid-cols-3">
                @foreach ([
                    ['Names or a message', 'Two names, a single name, a title or a short line. Typed exactly as it should appear, so check the spelling.', $facts['names'], 'M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25H12'],
                    ['A date', 'An anniversary, a birthday or a wedding day, picked from a calendar so it is always a real date.', $facts['date'], 'M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5'],
                    ['Your photo', 'One clear photo (JPG, PNG or WebP, up to 8 MB). Faces well lit and easy to see work best.', $facts['photo'], 'M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316a2.192 2.192 0 0 0-1.736-1.039 48.774 48.774 0 0 0-5.232 0 2.192 2.192 0 0 0-1.736 1.039l-.821 1.316Z M16.5 12.75a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0Z'],
                ] as [$title, $text, $count, $icon])
                    <div class="rounded-2xl border border-white/10 bg-white/5 p-5">
                        <svg class="size-7 text-amber-300" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $icon }}" /></svg>
                        <h3 class="mt-3 font-bold">{{ $title }}</h3>
                        <p class="mt-1.5 text-sm text-zinc-300">{{ $text }}</p>
                        @if ($count > 0)
                            <p class="mt-3 text-xs font-semibold text-amber-300">{{ $count }} {{ Str::plural('design', $count) }} take this</p>
                        @endif
                    </div>
                @endforeach
            </div>
            <p class="mt-6 flex items-start gap-2 text-sm text-zinc-300">
                <svg class="mt-0.5 size-5 shrink-0 text-emerald-400" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" /></svg>
                <span>Only what goes on the lamp. No design on {{ brand_name() }} may ask for your phone number, address, ID, bank, card or UPI details.</span>
            </p>
        </section>

        {{-- Chapter 4: photo to line art --}}
        <section aria-labelledby="ch-art" class="grid items-center gap-8 md:grid-cols-2 md:gap-14" {!! $reveal !!}>
            @if ($p = $pictureFor['art'])
                <figure class="order-last md:order-first">
                    <img src="{{ $p['src'] }}" @if ($p['srcset']) srcset="{{ $p['srcset'] }}" sizes="(min-width: 768px) 520px, 100vw" @endif
                         alt="{{ $p['alt'] }}" loading="lazy" decoding="async" class="aspect-square w-full rounded-3xl object-cover shadow-xl" />
                    <figcaption class="mt-2 text-center text-xs text-zinc-500">The photo becomes fine glowing lines in the acrylic.</figcaption>
                </figure>
            @endif
            <div>
                <p class="text-xs font-bold uppercase tracking-[0.2em] text-amber-600 dark:text-amber-400">Chapter 4</p>
                <h2 id="ch-art" class="mt-2 text-2xl font-black tracking-tight text-zinc-900 sm:text-4xl dark:text-white">How your photo becomes line art</h2>
                <p class="mt-4 text-zinc-600 dark:text-zinc-300">
                    Your photo is not printed in colour. The seller redraws it as fine lines and shading, and that drawing is engraved into the clear panel.
                    Lit from below, it glows in one soft colour, like a sketch made of light.
                </p>
                <h3 class="mt-6 font-bold text-zinc-900 dark:text-white">Tips for a photo that glows beautifully</h3>
                <ul class="mt-3 space-y-2 text-sm text-zinc-600 dark:text-zinc-300">
                    @foreach ([
                        'Faces close and clearly visible, looking towards the camera.',
                        'Good daylight; avoid dark rooms and strong shadows on the face.',
                        'No heavy filters, stickers or text on the photo.',
                        'The original photo from your phone, not a screenshot or a forwarded copy.',
                    ] as $tip)
                        <li class="flex gap-2"><span class="mt-1.5 size-1.5 shrink-0 rounded-full bg-amber-500"></span><span>{{ $tip }}</span></li>
                    @endforeach
                </ul>
            </div>
        </section>

        {{-- Chapter 5: light, size, base --}}
        <section aria-labelledby="ch-choose" {!! $reveal !!}>
            <p class="text-xs font-bold uppercase tracking-[0.2em] text-amber-600 dark:text-amber-400">Chapter 5</p>
            <h2 id="ch-choose" class="mt-2 text-2xl font-black tracking-tight text-zinc-900 sm:text-4xl dark:text-white">Choose your glow and your size</h2>
            <div class="mt-8 grid gap-4 md:grid-cols-3">
                <div class="rounded-2xl border border-zinc-200 bg-gradient-to-br from-amber-50 to-white p-5 dark:border-zinc-800 dark:from-amber-500/10 dark:to-zinc-900">
                    <span class="inline-block size-10 rounded-full bg-amber-200 shadow-[0_0_30px_8px_rgba(253,230,138,0.7)]" aria-hidden="true"></span>
                    <h3 class="mt-4 font-bold text-zinc-900 dark:text-white">Warm white</h3>
                    <p class="mt-1.5 text-sm text-zinc-600 dark:text-zinc-400">A soft, cosy glow, gentle enough for a bedroom at night. Most of our designs.</p>
                </div>
                <div class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                    <span class="inline-block size-10 rounded-full bg-gradient-to-tr from-pink-400 via-sky-400 to-amber-300" aria-hidden="true"></span>
                    <h3 class="mt-4 font-bold text-zinc-900 dark:text-white">Colour-changing</h3>
                    <p class="mt-1.5 text-sm text-zinc-600 dark:text-zinc-400">
                        Cycles through colours for a fun look in a kid's room.
                        @if ($facts['colour'] > 0) {{ $facts['colour'] }} of our lamps change colour. @endif
                    </p>
                </div>
                <div class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                    <div class="flex h-10 items-end gap-1.5" aria-hidden="true">
                        <span class="h-3 w-3 rounded-sm bg-amber-300"></span><span class="h-6 w-4 rounded-sm bg-amber-400"></span><span class="h-10 w-5 rounded-sm bg-amber-500"></span>
                    </div>
                    <h3 class="mt-4 font-bold text-zinc-900 dark:text-white">Small to statement</h3>
                    <p class="mt-1.5 text-sm text-zinc-600 dark:text-zinc-400">
                        @if ($facts['min_cm'] && $facts['max_cm'])
                            From {{ rtrim(rtrim(number_format($facts['min_cm'], 1), '0'), '.') }} cm little night lamps to {{ rtrim(rtrim(number_format($facts['max_cm'], 1), '0'), '.') }} cm table lamps.
                        @endif
                        Each product shows its size, so you know exactly what you get.
                    </p>
                </div>
            </div>
        </section>

        {{-- Chapter 6: who it is for --}}
        <section aria-labelledby="ch-gift" {!! $reveal !!}>
            <p class="text-xs font-bold uppercase tracking-[0.2em] text-amber-600 dark:text-amber-400">Chapter 6</p>
            <h2 id="ch-gift" class="mt-2 text-2xl font-black tracking-tight text-zinc-900 sm:text-4xl dark:text-white">A gift for the moments that matter</h2>
            <div class="mt-8 grid grid-cols-2 gap-3 sm:grid-cols-4">
                @php
                    $gifts = [
                        'gift_baby' => ['A new baby', 'Their first photo, kept glowing by the cot.'],
                        'gift_birthday' => ['Birthdays', 'A name and a smile that lights up their room.'],
                        'gift_anniversary' => ['Anniversaries', 'Your photo, both names and the date you said yes.'],
                        'gift_love' => ['Weddings & love', 'Couple photos framed in hearts and flowers.'],
                    ];
                @endphp
                @foreach ($gifts as $slot => [$title, $text])
                    <div class="group relative overflow-hidden rounded-2xl bg-zinc-900">
                        @if ($p = $pictureFor[$slot])
                            <img src="{{ $p['src'] }}" @if ($p['srcset']) srcset="{{ $p['srcset'] }}" sizes="(min-width: 640px) 25vw, 50vw" @endif alt="" loading="lazy" decoding="async" class="aspect-[3/4] w-full object-cover opacity-70 transition duration-500 group-hover:scale-105 group-hover:opacity-90" />
                        @else
                            <div class="aspect-[3/4] w-full bg-gradient-to-b from-amber-900 to-zinc-900"></div>
                        @endif
                        <div class="absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/90 to-transparent p-4 pt-12">
                            <h3 class="font-bold text-white">{{ $title }}</h3>
                            <p class="mt-1 text-xs text-zinc-200">{{ $text }}</p>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- The designs --}}
        @if ($this->lamps->isNotEmpty())
            <section aria-labelledby="ch-shop" {!! $reveal !!} data-test="personalised-designs">
                <div class="mb-6 flex items-end justify-between gap-4">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[0.2em] text-amber-600 dark:text-amber-400">Your turn</p>
                        <h2 id="ch-shop" class="mt-2 text-2xl font-black tracking-tight text-zinc-900 sm:text-4xl dark:text-white">Personalised lamps you can order today</h2>
                    </div>
                    <a href="{{ $shopUrl }}" wire:navigate class="shrink-0 text-sm font-semibold text-amber-600 hover:text-amber-700 dark:text-amber-400">View all →</a>
                </div>
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-5 lg:grid-cols-4">
                    @foreach ($this->lamps->take(8) as $product)
                        <x-product-card :product="$product" :summary="$this->summaries->get($product->id)" heading-tag="h3"
                                        sizes="(min-width: 1280px) 280px, (min-width: 1024px) 25vw, (min-width: 640px) 33vw, 50vw" />
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Questions --}}
        <section aria-labelledby="ch-faq" class="mx-auto max-w-3xl" {!! $reveal !!}>
            <h2 id="ch-faq" class="text-2xl font-black tracking-tight text-zinc-900 sm:text-3xl dark:text-white">Questions people ask</h2>
            <div class="mt-6 divide-y divide-zinc-200 rounded-2xl border border-zinc-200 bg-white dark:divide-zinc-800 dark:border-zinc-800 dark:bg-zinc-900">
                @foreach (self::FAQ as $item)
                    <details class="group p-5" @if ($loop->first) open @endif>
                        <summary class="flex cursor-pointer list-none items-center justify-between gap-4 font-semibold text-zinc-900 dark:text-white">
                            <h3 class="text-base">{{ $item['q'] }}</h3>
                            <span class="text-amber-600 transition group-open:rotate-45" aria-hidden="true">+</span>
                        </summary>
                        <p class="mt-3 text-sm text-zinc-600 dark:text-zinc-400">{{ $item['a'] }}</p>
                    </details>
                @endforeach
            </div>
        </section>

        {{-- Closing --}}
        <section class="relative overflow-hidden rounded-3xl bg-gradient-to-br from-zinc-900 via-zinc-950 to-black px-6 py-14 text-center text-white sm:py-20" {!! $reveal !!}>
            <div class="absolute left-1/2 top-0 size-72 -translate-x-1/2 -translate-y-1/2 rounded-full bg-amber-400/30 blur-3xl" aria-hidden="true"></div>
            <h2 class="relative text-3xl font-black tracking-tight sm:text-5xl">Turn a photo into a glow<br class="hidden sm:block"> they will keep forever.</h2>
            <p class="relative mx-auto mt-4 max-w-lg text-zinc-300">Pick a design, add your names, date and photo, and we will do the rest.</p>
            <a href="{{ $shopUrl }}" wire:navigate class="relative mt-8 inline-block rounded-xl bg-amber-500 px-8 py-3.5 text-sm font-bold text-zinc-950 shadow-lg transition hover:bg-amber-400">
                Start personalising
            </a>
            <p class="relative mt-4 text-sm text-zinc-400">Gifting 10 or more for your company or an event? <a href="{{ route('bulk-orders') }}" wire:navigate class="font-semibold text-amber-300 hover:underline">Send a bulk enquiry</a></p>
        </section>
    </div>
</div>
