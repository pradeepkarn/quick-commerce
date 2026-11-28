<?php

namespace App\Livewire\Storefront;

use App\Enquiries\Models\Enquiry;
use App\Enquiries\Services\EnquiryService;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Helpdesk\Services\HelpdeskService;
use App\Models\Product;
use App\Models\User;
use App\SEO\Enums\SeoSubjectType;
use App\SEO\Schema\BreadcrumbSchema;
use App\SEO\SeoData;
use App\SEO\Services\SeoDefaults;
use App\SEO\Services\SeoResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Bulk and corporate orders (docs/prompts/bulk-orders.md): a short explainer and the enquiry form. A visitor fills
 * it in first and signs in at the end; the answers and files wait in the session meanwhile. Sending saves the
 * enquiry and opens its support case, where the team replies. Orders then go through the normal cart.
 */
new #[Layout('layouts.storefront')] class extends Component {
    use WithFileUploads;

    public const DRAFT_KEY = 'enquiry_draft';

    public const FAQ = [
        ['q' => 'What is the minimum order?', 'a' => '10 pieces in total. They can be one design or a few different designs. For fewer pieces, add them to your cart as usual.'],
        ['q' => 'Can each piece have a different name or photo?', 'a' => 'Yes. Upload a list of names (Excel or CSV) with your enquiry, and share photos in the conversation. Each lamp is made with its own details.'],
        ['q' => 'Can you add our company logo?', 'a' => 'Yes. Upload your logo with the enquiry (PNG, JPG, SVG or PDF). We tell you which designs it suits best.'],
        ['q' => 'Do you give a GST invoice?', 'a' => 'Yes. Every order comes with a GST tax invoice. If you need your company details on it, add your company name and GSTIN to the enquiry and we will go through the invoice with you before you order.'],
        ['q' => 'How do we order after the enquiry?', 'a' => 'We reply with the designs and price in your support case on this website. When you are happy, you order through the normal cart and checkout; a special price for your quantity comes as a coupon code.'],
        ['q' => 'Can you deliver to several addresses?', 'a' => 'Yes. Tell us how many addresses and which cities in the enquiry, and we work out the delivery with you.'],
    ];

    public string $kind = 'company';

    public string $occasion = '';

    public string $companyName = '';

    public string $gstin = '';

    public bool $needsPo = false;

    public string $productSearch = '';

    /** @var list<int> */
    public array $productIds = [];

    public string $customDesign = '';

    public ?int $quantity = null;

    public string $personalisation = '';

    public string $neededBy = '';

    public string $delivery = 'one';

    public ?int $deliveryCount = null;

    public string $deliveryCities = '';

    public ?int $budget = null;

    public string $packaging = 'standard';

    public string $notes = '';

    public mixed $logo = null;

    public mixed $namesList = null;

    /** @var array<int, mixed> */
    public array $references = [];

    /**
     * Files kept while signing in. Locked: the browser cannot change these paths (only the server sets them, from the
     * session), so no one can point them at someone else's file.
     *
     * @var list<array{kind: string, path: string, name: string, mime: string, size: int}>
     */
    #[Locked]
    public array $draftFiles = [];

    public bool $restored = false;

    public function mount(): void
    {
        $draft = session(self::DRAFT_KEY);
        if (! is_array($draft)) {
            return;
        }

        foreach (['kind', 'occasion', 'companyName', 'gstin', 'needsPo', 'productIds', 'customDesign', 'quantity', 'personalisation', 'neededBy', 'delivery', 'deliveryCount', 'deliveryCities', 'budget', 'packaging', 'notes'] as $field) {
            if (array_key_exists($field, $draft['answers'] ?? [])) {
                $this->{$field} = $draft['answers'][$field];
            }
        }
        $folder = $this->draftFolder();
        $this->draftFiles = array_values(array_filter((array) ($draft['files'] ?? []), fn ($f) => is_array($f)
            && EnquiryService::isDraftPath((string) ($f['path'] ?? ''), $folder)
            && Storage::disk(EnquiryService::DISK)->exists((string) $f['path'])));
        $this->restored = true;
    }

    /**
     * Designs matching the search box: approved products on sale, not picked yet.
     *
     * @return Collection<int, Product>
     */
    #[Computed]
    public function productResults(): Collection
    {
        $term = trim($this->productSearch);
        if (mb_strlen($term) < 2) {
            return collect();
        }

        return Product::query()
            ->where('qc_status', ProductQcStatus::Approved)
            ->whereNotNull('buy_box_listing_id')
            ->where('title', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%')
            ->whereNotIn('id', $this->productIds)
            ->with(['images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderByDesc('is_primary')->orderBy('sort_order')])
            ->limit(6)
            ->get();
    }

    /**
     * @return Collection<int, Product>
     */
    #[Computed]
    public function pickedProducts(): Collection
    {
        if ($this->productIds === []) {
            return collect();
        }
        $products = Product::query()->whereIn('id', $this->productIds)
            ->with(['images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderByDesc('is_primary')->orderBy('sort_order')])
            ->get()->keyBy('id');

        return collect($this->productIds)->map(fn (int $id) => $products->get($id))->filter()->values();
    }

    public function addProduct(int $id): void
    {
        if (count($this->productIds) < EnquiryService::MAX_PRODUCTS && ! in_array($id, $this->productIds, true)) {
            $this->productIds[] = $id;
        }
        $this->productSearch = '';
        unset($this->pickedProducts, $this->productResults);
    }

    public function removeProduct(int $id): void
    {
        $this->productIds = array_values(array_filter($this->productIds, fn (int $p) => $p !== $id));
        unset($this->pickedProducts);
    }

    public function removeDraftFile(int $index): void
    {
        $file = $this->draftFiles[$index] ?? null;
        if ($file !== null && EnquiryService::isDraftPath($file['path'], $this->draftFolder())) {
            Storage::disk(EnquiryService::DISK)->delete($file['path']);
            unset($this->draftFiles[$index]);
            $this->draftFiles = array_values($this->draftFiles);
            $this->saveDraft();
        }
    }

    public function removeReference(int $index): void
    {
        unset($this->references[$index]);
        $this->references = array_values($this->references);
    }

    public function submit(EnquiryService $enquiries, HelpdeskService $helpdesk): void
    {
        // At most 10 tries an hour from one visitor, so the form cannot be used to flood the inbox or the disk
        $limitKey = 'enquiry-submit:'.(auth()->guard('web')->id() ?? request()->ip());
        if (RateLimiter::tooManyAttempts($limitKey, 10)) {
            $this->addError('form', 'You have sent this form many times. Please try again in an hour.');

            return;
        }
        RateLimiter::hit($limitKey, 3600);

        $this->gstin = strtoupper(trim($this->gstin));
        $this->validate(EnquiryService::fileRules(), [
            'logo.mimes' => 'The logo can be PNG, JPG, WEBP, SVG or PDF.',
            'namesList.mimes' => 'The names list can be an Excel (XLSX) or CSV file.',
            'namesList.extensions' => 'The names list can be an Excel (XLSX) or CSV file.',
            'logo.extensions' => 'The logo can be PNG, JPG, WEBP, SVG or PDF.',
            'references.*.extensions' => 'Reference pictures can be JPG, PNG or WEBP.',
            'references.max' => 'Add up to '.EnquiryService::MAX_REFERENCES.' reference pictures.',
            'references.*.mimes' => 'Reference pictures can be JPG, PNG or WEBP.',
        ]);
        if (count($this->references) + count(array_filter($this->draftFiles, fn ($f) => $f['kind'] === 'reference')) > EnquiryService::MAX_REFERENCES) {
            throw ValidationException::withMessages(['references' => 'Add up to '.EnquiryService::MAX_REFERENCES.' reference pictures.']);
        }
        // What each file really is, read from its bytes (a renamed file is refused)
        if ($this->logo && ! EnquiryService::contentAllowed($this->logo, 'logo')) {
            throw ValidationException::withMessages(['logo' => 'This file is not a real PNG, JPG, WEBP, SVG or PDF. Please upload the logo file itself.']);
        }
        if ($this->namesList && ! EnquiryService::contentAllowed($this->namesList, 'names')) {
            throw ValidationException::withMessages(['namesList' => 'This file is not a real Excel (XLSX) or CSV file.']);
        }
        foreach ($this->references as $reference) {
            if (! EnquiryService::contentAllowed($reference, 'reference')) {
                throw ValidationException::withMessages(['references' => 'One of the pictures is not a real JPG, PNG or WEBP image.']);
            }
        }

        $data = $enquiries->validate($this->answersForValidation());

        $user = auth()->guard('web')->user();
        if (! $user instanceof User) {
            // Sign in last: keep the answers and files, then come back here to send
            $token = session(self::DRAFT_KEY.'.token') ?: Str::random(32);
            $files = [...$this->draftFiles, ...$enquiries->storeFiles('enquiry-drafts/'.$token, $this->logo, $this->namesList, $this->references)];
            $this->draftFiles = $files;
            $this->logo = $this->namesList = null;
            $this->references = [];
            $this->saveDraft($token);
            session()->put('url.intended', route('bulk-orders').'#enquiry-form');
            $this->redirect(route('login'));

            return;
        }

        $files = [...$this->draftFiles, ...$enquiries->storeFiles('enquiry-drafts/u'.$user->id.'-'.Str::random(8), $this->logo, $this->namesList, $this->references)];
        $enquiry = $enquiries->create($user, $data, $files);

        try {
            $ticket = $helpdesk->openEnquiryTicket($user, 'Bulk enquiry '.$enquiry->reference.': '.$data['quantity'].' pieces'.($enquiry->company_name ? ' for '.$enquiry->company_name : ''), $enquiry->summary());
        } catch (\DomainException $e) {
            // The enquiry is kept for the team; the customer is told how to continue
            session()->forget(self::DRAFT_KEY);
            $this->addError('form', 'We saved your enquiry '.$enquiry->reference.', but could not open its support conversation: '.$e->getMessage());

            return;
        }

        $enquiries->linkTicket($enquiry, (string) $ticket->id, (string) $ticket->ticket_number);
        $enquiries->notifyTeam($enquiry);
        session()->forget(self::DRAFT_KEY);
        session()->flash('status', 'Thank you! We have your enquiry '.$enquiry->reference.'. We reply here.');
        $this->redirect(route('support.show', ['ticket' => $ticket->ticket_number]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function answersForValidation(): array
    {
        return [
            'kind' => $this->kind,
            'occasion' => $this->occasion,
            'company_name' => $this->companyName,
            'gstin' => $this->gstin === '' ? null : $this->gstin,
            'needs_po' => $this->needsPo,
            'product_ids' => $this->productIds,
            'custom_design' => $this->customDesign,
            'quantity' => $this->quantity,
            'personalisation' => $this->personalisation,
            'needed_by' => $this->neededBy === '' ? null : $this->neededBy,
            'delivery' => $this->delivery,
            'delivery_count' => $this->deliveryCount,
            'delivery_cities' => $this->deliveryCities,
            'budget_per_piece' => $this->budget,
            'packaging' => $this->packaging,
            'notes' => $this->notes,
        ];
    }

    /**
     * This visitor's own draft folder (from the session, never from the browser).
     */
    protected function draftFolder(): string
    {
        $token = session(self::DRAFT_KEY.'.token');

        return is_string($token) && preg_match('/^[A-Za-z0-9]{24,64}$/', $token) ? 'enquiry-drafts/'.$token : '';
    }

    protected function saveDraft(?string $token = null): void
    {
        session()->put(self::DRAFT_KEY, [
            'token' => $token ?? session(self::DRAFT_KEY.'.token'),
            'answers' => [
                'kind' => $this->kind, 'occasion' => $this->occasion, 'companyName' => $this->companyName, 'gstin' => $this->gstin,
                'needsPo' => $this->needsPo, 'productIds' => $this->productIds, 'customDesign' => $this->customDesign,
                'quantity' => $this->quantity, 'personalisation' => $this->personalisation, 'neededBy' => $this->neededBy,
                'delivery' => $this->delivery, 'deliveryCount' => $this->deliveryCount, 'deliveryCities' => $this->deliveryCities,
                'budget' => $this->budget, 'packaging' => $this->packaging, 'notes' => $this->notes,
            ],
            'files' => $this->draftFiles,
        ]);
    }

    public function seo(): SeoData
    {
        $defaults = app(SeoDefaults::class)->route('bulk-orders');
        $faq = [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => array_map(fn (array $item) => ['@type' => 'Question', 'name' => $item['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['a']]], self::FAQ),
        ];

        return app(SeoResolver::class)->apply(SeoSubjectType::Route, 'bulk-orders', SeoData::make(
            title: $defaults['title'],
            description: $defaults['description'],
            canonical: route('bulk-orders'),
            robots: 'index, follow, max-image-preview:large',
            schema: [BreadcrumbSchema::build([['name' => 'Home', 'url' => route('home')], ['name' => 'Bulk & corporate orders', 'url' => route('bulk-orders')]]), $faq],
        ));
    }
}; ?>

@php
    $input = 'w-full rounded-xl border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-amber-500 focus:ring-amber-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white';
    $label = 'block text-sm font-semibold text-zinc-800 dark:text-zinc-200';
    $hint = 'mt-1 text-xs text-zinc-500 dark:text-zinc-400';
    $err = 'mt-1 text-xs text-red-600 dark:text-red-400';
    $choice = fn (bool $on) => 'flex cursor-pointer items-start gap-2 rounded-xl border px-3 py-2.5 text-sm transition '.($on ? 'border-amber-400 bg-amber-50 font-semibold text-zinc-900 dark:bg-amber-500/10 dark:text-white' : 'border-zinc-200 text-zinc-700 hover:border-zinc-300 dark:border-zinc-700 dark:text-zinc-300');
    $signedIn = auth()->guard('web')->check();
@endphp

<div class="pb-16" data-test="bulk-orders-page">
    <nav aria-label="Breadcrumb" class="max-w-5xl mx-auto px-4 pt-4 text-xs text-zinc-500 sm:px-6 lg:px-8 dark:text-zinc-400">
        <a href="{{ route('home') }}" wire:navigate class="hover:text-amber-600">Home</a> <span aria-hidden="true">/</span>
        <span aria-current="page" class="font-medium text-zinc-700 dark:text-zinc-300">Bulk & corporate orders</span>
    </nav>

    <header class="max-w-5xl mx-auto px-4 pt-8 sm:px-6 lg:px-8">
        <p class="text-xs font-bold uppercase tracking-[0.2em] text-amber-600 dark:text-amber-400">10 pieces or more</p>
        <h1 class="mt-2 max-w-3xl text-3xl font-black leading-tight tracking-tight text-zinc-900 sm:text-5xl dark:text-white">Bulk and corporate gifts, made personal</h1>
        <p class="mt-4 max-w-2xl text-zinc-600 dark:text-zinc-300">
            Diwali gifts for your team, return gifts for a wedding, or lamps for an event: tell us what you need and we reply with
            designs and a price, right here on {{ brand_name() }}.
        </p>
        <ul class="mt-6 grid gap-3 sm:grid-cols-3">
            @foreach ([
                ['Your logo or their names', 'A company logo on every lamp, or a different name or photo on each one.'],
                ['GST invoice', 'Every order comes with a GST tax invoice you can download from your orders.'],
                ['One office or many homes', 'Delivered to one address, or to several across India.'],
            ] as [$t, $d])
                <li class="rounded-2xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                    <p class="font-bold text-zinc-900 dark:text-white">{{ $t }}</p>
                    <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ $d }}</p>
                </li>
            @endforeach
        </ul>
        <ol class="mt-6 flex flex-wrap gap-x-6 gap-y-2 text-sm text-zinc-600 dark:text-zinc-300">
            @foreach (['Send your enquiry', 'We reply with designs and a price', 'You order through the normal checkout'] as $n => $step)
                <li class="flex items-center gap-2"><span class="flex size-6 items-center justify-center rounded-full bg-amber-500 text-xs font-black text-zinc-950">{{ $n + 1 }}</span>{{ $step }}</li>
            @endforeach
        </ol>
    </header>

    <form wire:submit="submit" id="enquiry-form" class="max-w-3xl mx-auto mt-12 scroll-mt-20 space-y-8 px-4 sm:px-6" data-test="enquiry-form" novalidate>
        <h2 class="text-2xl font-black tracking-tight text-zinc-900 dark:text-white">Tell us what you need</h2>

        @if ($restored && $signedIn)
            <p class="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-300" data-test="draft-restored">
                You are signed in and your answers are here. Check them and press <strong>Send enquiry</strong>.
            </p>
        @endif
        @error('form') <p class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">{{ $message }}</p> @enderror

        {{-- 1. Who for --}}
        <fieldset class="space-y-3">
            <legend class="{{ $label }}">1. Who is it for?</legend>
            <div class="grid gap-2 sm:grid-cols-2">
                @foreach (Enquiry::KINDS as $value => $text)
                    <label class="{{ $choice($kind === $value) }}"><input type="radio" wire:model.live="kind" value="{{ $value }}" class="mt-0.5 text-amber-600"> {{ $text }}</label>
                @endforeach
            </div>
            @if ($kind === 'company')
                <div class="grid gap-3 rounded-2xl border border-zinc-200 p-4 sm:grid-cols-2 dark:border-zinc-800" data-test="company-fields">
                    <div class="sm:col-span-2">
                        <label for="companyName" class="{{ $label }}">Company name</label>
                        <input id="companyName" type="text" wire:model="companyName" maxlength="120" class="mt-1 {{ $input }}">
                        @error('company_name') <p class="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="gstin" class="{{ $label }}">GSTIN <span class="font-normal text-zinc-500">(optional)</span></label>
                        <input id="gstin" type="text" wire:model="gstin" maxlength="15" placeholder="27ABCDE1234F1Z5" class="mt-1 uppercase {{ $input }}">
                        @error('gstin') <p class="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <label class="flex items-center gap-2 self-end pb-2 text-sm text-zinc-700 dark:text-zinc-300"><input type="checkbox" wire:model="needsPo" class="rounded text-amber-600"> We need our purchase order number on the invoice</label>
                </div>
            @endif
        </fieldset>

        {{-- 2. Occasion --}}
        <div>
            <label for="occasion" class="{{ $label }}">2. What is the occasion?</label>
            <select id="occasion" wire:model="occasion" class="mt-1 {{ $input }}">
                <option value="">Choose…</option>
                @foreach (Enquiry::OCCASIONS as $value => $text) <option value="{{ $value }}">{{ $text }}</option> @endforeach
            </select>
            @error('occasion') <p class="{{ $err }}">Choose the occasion.</p> @enderror
        </div>

        {{-- 3. Designs --}}
        <div class="space-y-3">
            <p class="{{ $label }}">3. Which designs?</p>
            <p class="{{ $hint }} !mt-0">Pick up to {{ EnquiryService::MAX_PRODUCTS }} from the shop, or describe what you would like (or both).</p>
            <input type="search" wire:model.live.debounce.300ms="productSearch" placeholder="Search designs, e.g. couple lamp, Ganesha, baby" aria-label="Search designs" class="{{ $input }}" data-test="design-search">
            @if ($this->productResults->isNotEmpty())
                <ul class="divide-y divide-zinc-100 overflow-hidden rounded-xl border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
                    @foreach ($this->productResults as $p)
                        <li wire:key="r-{{ $p->id }}">
                            <button type="button" wire:click="addProduct({{ $p->id }})" class="flex w-full items-center gap-3 px-3 py-2 text-left text-sm hover:bg-zinc-50 dark:hover:bg-zinc-800">
                                <img src="{{ $p->images->first()?->url(160) ?? asset('storage/products/placeholder.svg') }}" alt="" class="size-10 rounded-md object-cover" loading="lazy">
                                <span class="min-w-0 flex-1 truncate">{{ $p->title }}</span>
                                <span class="text-xs font-semibold text-amber-600">Add</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($this->pickedProducts->isNotEmpty())
                <ul class="grid gap-2 sm:grid-cols-2" data-test="picked-designs">
                    @foreach ($this->pickedProducts as $p)
                        <li wire:key="p-{{ $p->id }}" class="flex items-center gap-3 rounded-xl border border-amber-300 bg-amber-50/60 p-2 text-sm dark:border-amber-800 dark:bg-amber-500/10">
                            <img src="{{ $p->images->first()?->url(160) ?? asset('storage/products/placeholder.svg') }}" alt="" class="size-10 rounded-md object-cover" loading="lazy">
                            <span class="min-w-0 flex-1 line-clamp-2">{{ $p->title }}</span>
                            <button type="button" wire:click="removeProduct({{ $p->id }})" class="text-xs font-semibold text-zinc-500 hover:text-red-600" aria-label="Remove {{ $p->title }}">Remove</button>
                        </li>
                    @endforeach
                </ul>
            @endif
            @error('product_ids') <p class="{{ $err }}">{{ $message }}</p> @enderror
            <textarea wire:model="customDesign" rows="2" maxlength="500" placeholder="Or describe it: e.g. our logo on a round lamp, warm white" aria-label="Describe the design" class="{{ $input }}"></textarea>
            @error('custom_design') <p class="{{ $err }}">{{ $message }}</p> @enderror
        </div>

        {{-- 4. Quantity and personalisation --}}
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="quantity" class="{{ $label }}">4. How many pieces in total?</label>
                <input id="quantity" type="number" min="{{ Enquiry::MIN_QUANTITY }}" inputmode="numeric" wire:model="quantity" class="mt-1 {{ $input }}">
                <p class="{{ $hint }}">{{ Enquiry::MIN_QUANTITY }} or more.</p>
                @error('quantity') <p class="{{ $err }}">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="neededBy" class="{{ $label }}">5. Needed by <span class="font-normal text-zinc-500">(optional)</span></label>
                <input id="neededBy" type="date" wire:model="neededBy" min="{{ now()->addDays(3)->toDateString() }}" class="mt-1 {{ $input }}">
                <p class="{{ $hint }}">Leave empty if there is no fixed date.</p>
                @error('needed_by') <p class="{{ $err }}">{{ $message }}</p> @enderror
            </div>
        </div>

        <fieldset class="space-y-2">
            <legend class="{{ $label }}">6. Personalisation</legend>
            @foreach (Enquiry::PERSONALISATION as $value => $text)
                <label class="{{ $choice($personalisation === $value) }}"><input type="radio" wire:model.live="personalisation" value="{{ $value }}" class="mt-0.5 text-amber-600"> {{ $text }}</label>
            @endforeach
            @error('personalisation') <p class="{{ $err }}">Choose one.</p> @enderror
        </fieldset>

        {{-- 7. Files --}}
        <div class="space-y-3 rounded-2xl border border-zinc-200 p-4 dark:border-zinc-800">
            <p class="{{ $label }}">7. Files <span class="font-normal text-zinc-500">(optional)</span></p>
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label for="logo" class="text-xs font-semibold text-zinc-700 dark:text-zinc-300">Logo (PNG, JPG, SVG or PDF, up to 5 MB)</label>
                    <input id="logo" type="file" wire:model="logo" accept=".png,.jpg,.jpeg,.webp,.svg,.pdf" class="mt-1 block w-full text-xs">
                    @error('logo') <p class="{{ $err }}">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="namesList" class="text-xs font-semibold text-zinc-700 dark:text-zinc-300">Names list (Excel XLSX or CSV, up to 2 MB)</label>
                    <input id="namesList" type="file" wire:model="namesList" accept=".csv,.xlsx" class="mt-1 block w-full text-xs">
                    @error('namesList') <p class="{{ $err }}">{{ $message }}</p> @enderror
                </div>
            </div>
            <div>
                <label for="references" class="text-xs font-semibold text-zinc-700 dark:text-zinc-300">Reference pictures (up to {{ EnquiryService::MAX_REFERENCES }}, JPG, PNG or WEBP)</label>
                <input id="references" type="file" wire:model="references" multiple accept=".png,.jpg,.jpeg,.webp" class="mt-1 block w-full text-xs">
                @error('references') <p class="{{ $err }}">{{ $message }}</p> @enderror
                @error('references.*') <p class="{{ $err }}">{{ $message }}</p> @enderror
            </div>
            <div wire:loading wire:target="logo,namesList,references" class="text-xs text-zinc-500">Uploading…</div>
            @if ($draftFiles !== [])
                <ul class="space-y-1 text-xs" data-test="draft-files">
                    @foreach ($draftFiles as $i => $file)
                        <li class="flex items-center justify-between gap-2 rounded-lg bg-zinc-50 px-2 py-1 dark:bg-zinc-800">
                            <span class="truncate">{{ ['logo' => 'Logo', 'names' => 'Names list', 'reference' => 'Picture'][$file['kind']] ?? 'File' }}: {{ $file['name'] }}</span>
                            <button type="button" wire:click="removeDraftFile({{ $i }})" class="font-semibold text-zinc-500 hover:text-red-600">Remove</button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        {{-- 8. Delivery --}}
        <fieldset class="space-y-3">
            <legend class="{{ $label }}">8. Delivery</legend>
            <div class="grid gap-2 sm:grid-cols-2">
                @foreach (Enquiry::DELIVERY as $value => $text)
                    <label class="{{ $choice($delivery === $value) }}"><input type="radio" wire:model.live="delivery" value="{{ $value }}" class="mt-0.5 text-amber-600"> {{ $text }}</label>
                @endforeach
            </div>
            @if ($delivery === 'many')
                <div>
                    <label for="deliveryCount" class="text-xs font-semibold text-zinc-700 dark:text-zinc-300">How many addresses?</label>
                    <input id="deliveryCount" type="number" min="2" inputmode="numeric" wire:model="deliveryCount" class="mt-1 {{ $input }}">
                    @error('delivery_count') <p class="{{ $err }}">{{ $message }}</p> @enderror
                </div>
            @endif
            <div>
                <label for="deliveryCities" class="text-xs font-semibold text-zinc-700 dark:text-zinc-300">Which cities? <span class="font-normal text-zinc-500">(optional)</span></label>
                <input id="deliveryCities" type="text" wire:model="deliveryCities" maxlength="200" placeholder="e.g. Pune, Mumbai" class="mt-1 {{ $input }}">
                <p class="{{ $hint }}">We take the full addresses later, from your saved addresses.</p>
                @error('delivery_cities') <p class="{{ $err }}">{{ $message }}</p> @enderror
            </div>
        </fieldset>

        {{-- 9. Budget, packaging, notes --}}
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="budget" class="{{ $label }}">9. Budget per piece <span class="font-normal text-zinc-500">(optional, ₹)</span></label>
                <input id="budget" type="number" min="50" inputmode="numeric" wire:model="budget" class="mt-1 {{ $input }}">
                @error('budget_per_piece') <p class="{{ $err }}">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="packaging" class="{{ $label }}">10. Packaging</label>
                <select id="packaging" wire:model="packaging" class="mt-1 {{ $input }}">
                    @foreach (Enquiry::PACKAGING as $value => $text) <option value="{{ $value }}">{{ $text }}</option> @endforeach
                </select>
            </div>
        </div>
        <div>
            <label for="notes" class="{{ $label }}">11. Anything else? <span class="font-normal text-zinc-500">(optional)</span></label>
            <textarea id="notes" wire:model="notes" rows="4" maxlength="1000" class="mt-1 {{ $input }}"></textarea>
            <p class="{{ $hint }}">No phone numbers or bank details, please. We reply to you here, on the website.</p>
            @error('notes') <p class="{{ $err }}">{{ $message }}</p> @enderror
        </div>

        <div class="rounded-2xl bg-zinc-950 p-5 text-white">
            <button type="submit" class="w-full rounded-xl bg-amber-500 px-6 py-3.5 text-sm font-bold text-zinc-950 hover:bg-amber-400 disabled:opacity-60" wire:loading.attr="disabled" wire:target="submit" data-test="send-enquiry">
                <span wire:loading.remove wire:target="submit">{{ $signedIn ? 'Send enquiry' : 'Sign in and send' }}</span>
                <span wire:loading wire:target="submit">Sending…</span>
            </button>
            <p class="mt-2 text-center text-xs text-zinc-400">
                @if ($signedIn)
                    Your enquiry opens a conversation in My support, where we reply.
                @else
                    You sign in with your mobile number (a one-time code). Your answers and files are kept.
                @endif
            </p>
        </div>
    </form>

    <section aria-labelledby="bulk-faq" class="max-w-3xl mx-auto mt-16 px-4 sm:px-6">
        <h2 id="bulk-faq" class="text-2xl font-black tracking-tight text-zinc-900 dark:text-white">Questions</h2>
        <div class="mt-4 divide-y divide-zinc-200 rounded-2xl border border-zinc-200 bg-white dark:divide-zinc-800 dark:border-zinc-800 dark:bg-zinc-900">
            @foreach (self::FAQ as $item)
                <details class="group p-5">
                    <summary class="flex cursor-pointer list-none items-center justify-between gap-4 font-semibold text-zinc-900 dark:text-white">
                        <h3 class="text-base">{{ $item['q'] }}</h3><span class="text-amber-600 transition group-open:rotate-45" aria-hidden="true">+</span>
                    </summary>
                    <p class="mt-3 text-sm text-zinc-600 dark:text-zinc-400">{{ $item['a'] }}</p>
                </details>
            @endforeach
        </div>
    </section>
</div>
