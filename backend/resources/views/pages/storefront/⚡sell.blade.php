<?php

use App\Catalog\Services\HomeFocus;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Vertical;
use App\SEO\Enums\SeoSubjectType;
use App\SEO\SeoData;
use App\SEO\Services\SeoDefaults;
use App\SEO\Services\SeoResolver;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Sell on Khilauna": the public page that invites toy and baby product sellers and tells them what selling here is like and sends them to the
 * application (seller.apply). Every promise on it is something the site does today; fees are not advertised as
 * free, the fee calculator shows them after sign-in.
 */
new #[Layout('layouts.storefront')] class extends Component {
    /**
     * Questions sellers ask, shown on the page and as FAQ structured data.
     */
    public const FAQ = [
        ['q' => 'Do I need GST to apply?', 'a' => 'You can apply without a GSTIN. The form asks for it only if you have one. Whether your business needs GST registration depends on your turnover and where you sell, so please check with your CA.'],
        ['q' => 'What does it cost to sell?', 'a' => 'Fees depend on the category and the price of the product. After you sign up, the fee calculator shows exactly what you take home from each sale, before you list anything.'],
        ['q' => 'Who delivers the orders?', 'a' => 'Our courier partner picks up the parcel from your pickup address. You pack the order and stick on the label from your seller panel.'],
        ['q' => 'When do I get paid?', 'a' => 'When an order is fully closed: delivered to the buyer, its return window is over, and no return, claim or other check is still open. Closed orders are added to our weekly payout and paid straight to your bank account, once your balance is at least Rs 1,000.'],
        ['q' => 'Do toys need BIS certification?', 'a' => 'Yes. Under the Toys (Quality Control) Order, toys for children under 14 sold in India must carry the ISI mark under a BIS licence. When a category needs it, our product form asks for your licence details.'],
        ['q' => 'Can I sell personalised products?', 'a' => 'Yes. You can ask buyers for a name, a date or a photo when they order, and you see their details with the order.'],
        ['q' => 'How long does approval take?', 'a' => 'Our team checks every application by hand and emails you as soon as your store is approved. Each product is also checked before it goes live.'],
    ];

    /**
     * Admins only until the page is made public (catalog.sell_page_public); everyone else gets "not found".
     */
    public function mount(): void
    {
        abort_unless(self::isPublic() || Auth::guard('admin')->check(), 404);
    }

    public static function isPublic(): bool
    {
        return (bool) config('catalog.sell_page_public', false);
    }

    /**
     * Where the main button goes, and what it says, for this visitor.
     *
     * @return array{url: string, label: string}
     */
    #[Computed]
    public function cta(): array
    {
        $status = Auth::user()?->sellerProfile?->status;

        return match ($status) {
            SellerStatus::Approved, SellerStatus::Suspended => ['url' => route('seller.dashboard'), 'label' => 'Go to your seller panel'],
            SellerStatus::Draft, SellerStatus::Pending, SellerStatus::Rejected => ['url' => route('seller.apply'), 'label' => 'Continue your application'],
            default => ['url' => route('seller.apply'), 'label' => 'Start selling'],
        };
    }

    /**
     * Baby products and toys from the shop, to show sellers the kind of products we want: baby items first, plus one
     * baby-themed acrylic lamp (first birthday, a baby or child design) in second place.
     *
     * @return list<array{url: string, srcset: string|null, alt: string}>
     */
    #[Computed]
    public function showcase(): array
    {
        $categoryIds = Category::where(fn ($q) => $q->where('slug', 'like', '%toy%')->orWhere('slug', 'like', '%baby%'))->pluck('id');
        $products = Product::query()
            ->whereIn('vertical_id', Vertical::whereIn('category_id', $categoryIds)->pluck('id'))
            ->where('qc_status', ProductQcStatus::Approved)
            ->orderByRaw("CASE WHEN LOWER(title) LIKE '%baby%' OR LOWER(title) LIKE '%rattle%' OR LOWER(title) LIKE '%stack%' OR LOWER(title) LIKE '%squeez%' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->limit(12)
            ->get(['id', 'title']);

        $acrylic = app(HomeFocus::class)->onSale()
            ->where(fn ($q) => $q->where('products.title', 'like', '%birthday%')
                ->orWhere('products.title', 'like', '%baby%')
                ->orWhere('products.title', 'like', '%child%'))
            ->where('products.title', 'not like', '%krishna%')
            ->orderByRaw("CASE WHEN LOWER(products.title) LIKE '%birthday%' THEN 0 WHEN LOWER(products.title) LIKE '%child%' THEN 1 ELSE 2 END")
            ->first(['products.id', 'products.title']);
        if ($acrylic) {
            $products = $products->take(1)->push($acrylic)->concat($products->slice(1))->values();
        }
        $images = ProductImage::whereIn('product_id', $products->pluck('id'))
            ->where('is_primary', true)
            ->where('status', ProductImageStatus::Live)
            ->get()
            ->keyBy('product_id');

        $out = [];
        $seen = [];
        foreach ($products as $product) {
            $image = $images->get($product->id);
            // One of each design: copies of a listing share a title
            $key = mb_strtolower(trim((string) $product->title));
            if (isset($seen[$key]) || ! $image || ! ($url = $image->url(640))) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['url' => $url, 'srcset' => $image->srcset(), 'alt' => (string) $product->title];
            if (count($out) === 4) {
                break;
            }
        }

        return $out;
    }

    #[Computed]
    public function seo(): SeoData
    {
        $defaults = app(SeoDefaults::class)->route('sell');
        $faq = [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => array_map(fn (array $item) => [
                '@type' => 'Question',
                'name' => $item['q'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['a']],
            ], self::FAQ),
        ];

        return app(SeoResolver::class)->apply(SeoSubjectType::Route, 'sell', SeoData::make(
            title: $defaults['title'],
            description: $defaults['description'],
            canonical: route('sell'),
            // Kept out of search engines while only admins can see it
            robots: self::isPublic() ? 'index, follow, max-image-preview:large' : 'noindex, nofollow',
            schema: [$faq],
        ));
    }
}; ?>

@php
    $cta = $this->cta;
    $card = 'rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900';
    $icon = 'flex size-10 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-400';
@endphp

<div class="space-y-14 pb-16 sm:space-y-20" data-test="sell-page">
    @unless (self::isPublic())
        <div class="bg-amber-100 px-4 py-2 text-center text-sm font-medium text-amber-900 dark:bg-amber-500/20 dark:text-amber-200" data-test="sell-preview-note">
            Admin preview: only signed-in admins can see this page until it is made public.
        </div>
    @endunless
    {{-- Hero --}}
    <section class="relative overflow-hidden bg-zinc-900 text-white dark:bg-zinc-950">
        <div class="pointer-events-none absolute inset-0 bg-[radial-gradient(ellipse_at_75%_60%,rgba(245,158,11,0.28),transparent_60%)]"></div>
        <div class="relative mx-auto grid max-w-7xl items-center gap-10 px-4 py-12 sm:px-6 sm:py-16 lg:grid-cols-2 lg:px-8">
            <div>
                <span class="inline-flex rounded-full border border-amber-400/40 bg-amber-400/10 px-3 py-1 text-xs font-semibold tracking-wide text-amber-300">For toy and baby product sellers</span>
                <h1 class="mt-4 text-3xl font-extrabold leading-tight tracking-tight sm:text-5xl">
                    Sell your toys and baby products to parents across India
                </h1>
                <p class="mt-3 text-lg font-semibold text-amber-300" lang="hi">अपने खिलौने और बेबी प्रोडक्ट पूरे भारत में बेचें</p>
                <p class="mt-4 max-w-xl text-base text-zinc-300">
                    Khilauna means toy. We are building the place where parents and families shop for toys, baby products and gifts
                    for little ones. You list your products. We bring the buyers, the delivery and the payments.
                </p>
                <div class="mt-7 flex flex-wrap gap-3">
                    <a href="{{ $cta['url'] }}" data-test="sell-cta" class="rounded-xl bg-amber-500 px-6 py-3 text-sm font-bold text-zinc-900 shadow-lg shadow-amber-500/20 transition hover:bg-amber-400">
                        {{ $cta['label'] }}
                    </a>
                    <a href="#how-it-works" class="rounded-xl border border-white/25 px-6 py-3 text-sm font-semibold text-white transition hover:bg-white/10">
                        How it works
                    </a>
                </div>
                <ul class="mt-8 grid gap-3 text-sm text-zinc-200 sm:grid-cols-3">
                    <li class="flex items-center gap-2"><span class="text-amber-400">✓</span> Pickup from your address</li>
                    <li class="flex items-center gap-2"><span class="text-amber-400">✓</span> Weekly payouts to your bank</li>
                    <li class="flex items-center gap-2"><span class="text-amber-400">✓</span> Cash on delivery and online</li>
                </ul>
            </div>

            @if (count($this->showcase) >= 2)
                <div class="grid grid-cols-2 gap-3 sm:gap-4" aria-hidden="true">
                    @foreach ($this->showcase as $i => $item)
                        <div class="overflow-hidden rounded-2xl border border-amber-200/40 bg-black shadow-2xl shadow-amber-500/10 {{ $i % 2 === 1 ? 'translate-y-6' : '' }}">
                            <img src="{{ $item['url'] }}" @if ($item['srcset']) srcset="{{ $item['srcset'] }}" sizes="(min-width: 1024px) 300px, 45vw" @endif
                                 alt="" loading="{{ $i < 2 ? 'eager' : 'lazy' }}" width="640" height="640" class="aspect-square size-full object-cover" />
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    {{-- Who it is for --}}
    <section class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
        <h2 class="text-2xl font-bold tracking-tight text-zinc-900 sm:text-3xl dark:text-white">Made for toy and baby brands</h2>
        <p class="mt-2 max-w-2xl text-zinc-600 dark:text-zinc-400">Our buyers are parents, grandparents and families shopping for little ones. If you make or sell any of these, they are looking for you.</p>
        <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                ['🧸', 'Toys', 'Soft toys, stacking and learning toys, puzzles, wooden toys, musical and ride-on toys.'],
                ['👶', 'Baby products', 'Rattles, teethers, baby care, bath and feeding items, and baby gear.'],
                ['🎒', 'Kids and school', 'Stationery, school bags, art and craft, and games for older kids.'],
                ['🎁', 'Gifts for little ones', 'Birthday and return gifts, night lamps, name plates and personalised gifts.'],
            ] as [$emoji, $title, $text])
                <div class="{{ $card }}">
                    <div class="text-2xl" aria-hidden="true">{{ $emoji }}</div>
                    <h3 class="mt-3 font-semibold text-zinc-900 dark:text-white">{{ $title }}</h3>
                    <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ $text }}</p>
                </div>
            @endforeach
        </div>
        <p class="mt-4 text-sm text-zinc-500 dark:text-zinc-400">Sell something else for families? Other categories are welcome too.</p>
    </section>

    {{-- Why sell here --}}
    <section class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
        <h2 class="text-2xl font-bold tracking-tight text-zinc-900 sm:text-3xl dark:text-white">Why sell on {{ brand_name() }}</h2>
        <p class="mt-1 font-medium text-amber-700 dark:text-amber-400" lang="hi">आप बनाइए, बाकी काम हम संभालेंगे</p>
        <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ([
                ['Buyers shopping for little ones', 'Our name means toy, and our shop, blog and search are built for families buying for children. We promote the shop online so parents find your products.', 'M15.75 10.5V6a3.75 3.75 0 1 0-7.5 0v4.5m11.356-1.993 1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 0 1-1.12-1.243l1.264-12A1.125 1.125 0 0 1 5.513 7.5h12.974c.576 0 1.059.435 1.119 1.007Z'],
                ['We handle delivery', 'Our courier partner picks up from your address. Pack the order, stick on the label from your panel, and hand it over.', 'M8.25 18.75a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 0 1-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 0 0-3.213-9.193 2.056 2.056 0 0 0-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 0 0-10.026 0 1.106 1.106 0 0 0-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12'],
                ['Weekly payouts', 'Once an order is delivered, its return window is over and every check is cleared, its money joins the next weekly payout to your bank (minimum Rs 1,000).', 'M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 0 0-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 0 1-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 0 0 3 15h-.75M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm3 0h.008v.008H18V10.5Zm-12 0h.008v.008H6V10.5Z'],
                ['Cash on delivery and online', 'Buyers pay the way they trust most. Either way, you are paid in the weekly payout once the order is closed.', 'M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 0 0 2.25-2.25V6.75A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25v10.5A2.25 2.25 0 0 0 4.5 19.5Z'],
                ['List in minutes', 'Start with your photos. Our product form can help write the title and description for you, and asks for safety details like BIS only where needed.', 'M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316a2.192 2.192 0 0 0-1.736-1.039 48.774 48.774 0 0 0-5.232 0 2.192 2.192 0 0 0-1.736 1.039l-.821 1.316Z M16.5 12.75a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0Z'],
                ['Invoices, reports and support', 'A tax invoice for every order, GST and TCS reports, payment statements, and a support desk for your questions.', 'M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z'],
            ] as [$title, $text, $path])
                <div class="{{ $card }} flex gap-4">
                    <div class="{{ $icon }}">
                        <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $path }}" /></svg>
                    </div>
                    <div>
                        <h3 class="font-semibold text-zinc-900 dark:text-white">{{ $title }}</h3>
                        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ $text }}</p>
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    {{-- Fees --}}
    <section class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
        <div class="flex flex-col gap-5 rounded-2xl border border-amber-200 bg-amber-50 p-6 sm:flex-row sm:items-center sm:justify-between sm:p-8 dark:border-amber-500/30 dark:bg-amber-500/10" data-test="sell-fees">
            <div>
                <h2 class="text-xl font-bold text-zinc-900 sm:text-2xl dark:text-white">Clear fees, no surprises</h2>
                <p class="mt-2 max-w-2xl text-sm text-zinc-700 dark:text-zinc-300">
                    Fees depend on the category and the price of what you sell. After you sign up, the fee calculator shows exactly
                    what you take home from each sale, before you list anything. No hidden charges.
                </p>
            </div>
            <a href="{{ route('seller.fees.calculator') }}" class="shrink-0 rounded-xl border border-zinc-900 px-5 py-2.5 text-sm font-semibold text-zinc-900 transition hover:bg-zinc-900 hover:text-white dark:border-white dark:text-white dark:hover:bg-white dark:hover:text-zinc-900">
                Open the fee calculator
            </a>
        </div>
    </section>

    {{-- How it works --}}
    <section id="how-it-works" class="mx-auto max-w-7xl scroll-mt-24 px-4 sm:px-6 lg:px-8">
        <h2 class="text-2xl font-bold tracking-tight text-zinc-900 sm:text-3xl dark:text-white">How it works</h2>
        <p class="mt-1 font-medium text-amber-700 dark:text-amber-400" lang="hi">चार आसान कदम</p>
        <ol class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                ['Apply', 'About 10 minutes. Your store name, pickup address, PAN, bank account, and ID and address proof.'],
                ['We review', 'Our team checks your details and emails you as soon as your store is approved.'],
                ['List your products', 'Add photos, price and stock. We check each product before it goes live.'],
                ['Ship and get paid', 'Pack each order for pickup. Once it is delivered and closed, your money comes in the weekly payout.'],
            ] as $n => [$title, $text])
                <li class="{{ $card }}">
                    <span class="flex size-9 items-center justify-center rounded-full bg-zinc-900 text-sm font-bold text-white dark:bg-white dark:text-zinc-900">{{ $n + 1 }}</span>
                    <h3 class="mt-3 font-semibold text-zinc-900 dark:text-white">{{ $title }}</h3>
                    <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ $text }}</p>
                </li>
            @endforeach
        </ol>
    </section>

    {{-- What you need --}}
    <section class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
        <div class="grid gap-6 lg:grid-cols-2">
            <div class="{{ $card }}">
                <h2 class="text-xl font-bold text-zinc-900 dark:text-white">Keep these ready</h2>
                <ul class="mt-4 space-y-2.5 text-sm text-zinc-700 dark:text-zinc-300">
                    @foreach ([
                        'PAN card number',
                        'Bank account: holder name, account number and IFSC',
                        'ID proof: PAN card, Aadhaar or passport',
                        'Address proof: electricity bill, bank statement or rent agreement',
                        'A pickup address, phone number and email for your store',
                        'GSTIN, if you have one',
                        'For toys: your BIS licence (ISI mark) details',
                    ] as $item)
                        <li class="flex gap-2"><span class="text-amber-600 dark:text-amber-400" aria-hidden="true">✓</span> {{ $item }}</li>
                    @endforeach
                </ul>
            </div>
            <div class="{{ $card }}">
                <h2 class="text-xl font-bold text-zinc-900 dark:text-white">Questions sellers ask</h2>
                <div class="mt-3 divide-y divide-zinc-200 dark:divide-zinc-800" data-test="sell-faq">
                    @foreach (self::FAQ as $item)
                        <details class="group py-3">
                            <summary class="flex cursor-pointer list-none items-center justify-between gap-3 text-sm font-semibold text-zinc-900 dark:text-white">
                                {{ $item['q'] }}
                                <span class="text-zinc-400 transition group-open:rotate-45" aria-hidden="true">+</span>
                            </summary>
                            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">{{ $item['a'] }}</p>
                        </details>
                    @endforeach
                </div>
            </div>
        </div>
    </section>

    {{-- Final call --}}
    <section class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
        <div class="flex flex-col items-start gap-4 rounded-2xl bg-zinc-900 p-6 text-white sm:flex-row sm:items-center sm:justify-between sm:p-8 dark:bg-zinc-800">
            <div>
                <h2 class="text-xl font-bold sm:text-2xl">Ready to start selling?</h2>
                <p class="mt-1 font-medium text-amber-300" lang="hi">आज ही अपना स्टोर शुरू करें</p>
                <p class="mt-2 max-w-xl text-sm text-zinc-300">The application takes about 10 minutes. You can save it and finish later.</p>
            </div>
            <a href="{{ $cta['url'] }}" class="shrink-0 rounded-xl bg-amber-500 px-6 py-3 text-sm font-bold text-zinc-900 transition hover:bg-amber-400">
                {{ $cta['label'] }}
            </a>
        </div>
    </section>
</div>
