<?php

use App\Stores\Tenancy\MerchantContext;
use App\Catalog\Services\DeclarationService;
use App\Catalog\Support\EditsDeclaration;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\VariantQcStatus;
use App\Models\Brand;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SellerProfile;
use App\Services\VariantOfferValidator;
use App\Services\VariantSyncService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.seller')] #[Title('Edit Product')] class extends Component {
    use EditsDeclaration;
    use WithFileUploads;

    public Product $product;
    #[Locked]
    public bool $isCreator = false;

    // Content fields (only editable by creator)
    public string $title = '';
    public string $description = '';
    public array $highlights = [];
    public array $specs = [];
    public ?int $brand_id = null;
    public string $generic_name = '';
    public string $net_quantity = '';
    public string $net_quantity_unit = 'count';

    // Listing fields (for each variant listed by this seller)
    public array $sellerListings = []; // [variant_id => [id, sku, mrp, selling_price, stock, status, variant_key]]

    /** Settlement pricing (docs/prompts/settlement-pricing.md): the packed box per variant [variant_id => [grams, length, width, height]] */
    public array $packing = [];

    /** "I want to get Rs" typed per variant, to fill the price from */
    public array $wanted = [];

    // Image upload
    public array $newImages = [];

    public function mount(Product $product): void
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        /** @var SellerProfile|null $seller */
        $seller = MerchantContext::merchant();

        if (! $seller || $seller->status->value !== 'approved') {
            $this->redirect(route('seller.apply'), navigate: true);

            return;
        }

        $this->isCreator = ($product->created_by === $seller->id);
        abort_unless($this->isCreator || $product->qc_status === ProductQcStatus::Approved, 404);

        // Drafts are finished in the wizard, which runs the checks before QC.
        if ($product->qc_status === ProductQcStatus::Draft) {
            $this->redirect(route('seller.products.create', ['draft' => $product->id]), navigate: true);

            return;
        }

        $this->product = $product;
        $this->loadVisibleCatalog();

        $this->title = $product->title;
        $this->description = $product->description ?? '';
        $this->highlights = ! empty($product->highlights) ? $product->highlights : [''];
        $this->specs = $product->specs ?? [];
        $this->brand_id = $product->brand_id;

        // Declarations awaiting QC show their pending value, so the creator sees what they submitted
        $pending = $this->isCreator ? (array) $product->pending_changes : [];
        $netQuantity = $pending['net_quantity'] ?? $product->net_quantity;
        $this->generic_name = (string) ($pending['generic_name'] ?? $product->generic_name ?? '');
        $this->net_quantity = $netQuantity !== null ? rtrim(rtrim(number_format((float) $netQuantity, 3, '.', ''), '0'), '.') : '';
        $this->net_quantity_unit = (string) ($pending['net_quantity_unit'] ?? $product->net_quantity_unit->value ?? 'count');

        $this->fillDeclaration($product);

        // Load seller's listings for this product's variants
        $this->loadSellerListings($seller->id);
        $this->loadPacking();
    }

    public function hydrate(): void
    {
        $this->isCreator = $this->product->created_by === MerchantContext::merchant()?->id;
        abort_unless($this->isCreator || $this->product->qc_status === ProductQcStatus::Approved, 404);
        $this->loadVisibleCatalog();
    }

    private function loadVisibleCatalog(): void
    {
        $relations = ['vertical.attributes', 'brand', 'variants.listings', 'images'];
        if (! $this->isCreator) {
            $relations['variants'] = fn ($variants) => $variants->where('qc_status', VariantQcStatus::Approved);
            $relations['images'] = fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]);
        }

        $this->product->load($relations);
    }

    protected function loadPacking(): void
    {
        $this->packing = [];
        foreach ($this->product->variants as $variant) {
            $box = \App\Pricing\ListingPricer::boxCm($variant);
            $grams = \App\Pricing\ListingPricer::packedGrams($variant);
            $this->packing[$variant->id] = [
                'grams' => $grams !== null ? (string) $grams : '',
                'length' => $box !== null ? (string) $box['length'] : '',
                'width' => $box !== null ? (string) $box['width'] : '',
                'height' => $box !== null ? (string) $box['height'] : '',
            ];
        }
    }

    /**
     * The packed box and weight of each variant (creator only): courier logistics data, saved without QC.
     */
    public function savePacking(): void
    {
        abort_unless($this->isCreator, 403);
        $rules = [];
        foreach (array_keys($this->packing) as $vId) {
            $rules["packing.{$vId}.grams"] = ['required', 'integer', 'min:10', 'max:100000'];
            foreach (['length', 'width', 'height'] as $side) {
                $rules["packing.{$vId}.{$side}"] = ['required', 'integer', 'min:1', 'max:300'];
            }
        }
        $this->validate($rules, [], ['packing.*.grams' => 'packed weight', 'packing.*.length' => 'length', 'packing.*.width' => 'width', 'packing.*.height' => 'height']);

        foreach ($this->product->variants as $variant) {
            $row = $this->packing[$variant->id] ?? null;
            if ($row === null) {
                continue;
            }
            $variant->update([
                'weight' => round(((int) $row['grams']) / 1000, 3),
                'dimensions' => ['length' => (int) $row['length'], 'width' => (int) $row['width'], 'height' => (int) $row['height']],
            ]);
        }

        $this->product->refresh();
        $this->loadPacking();
        session()->flash('status', 'Packing saved. Shipping is worked out from this box.');
    }

    /** A listing to price: the seller's own, or an unsaved one for a variant they have not listed yet */
    public function pricingListing(int $variantId): ?Listing
    {
        $variant = $this->product->variants->firstWhere('id', $variantId);
        if ($variant === null) {
            return null;
        }
        $seller = MerchantContext::merchant();
        $listing = $variant->listings->firstWhere('seller_profile_id', $seller?->id) ?? new Listing(['seller_profile_id' => $seller?->id, 'product_variant_id' => $variantId]);
        $listing->setRelation('variant', $variant->setRelation('product', $this->product));
        $listing->setRelation('sellerProfile', $seller);

        return $listing;
    }

    /** What the seller gets at the price typed in the row */
    public function youGet(int $variantId): ?\App\Pricing\SettlementPrice
    {
        $price = (int) round(((float) ($this->sellerListings[$variantId]['selling_price'] ?? 0)) * 100);
        $listing = $this->pricingListing($variantId);

        return $price > 0 && $listing !== null ? app(\App\Pricing\ListingPricer::class)->quote($listing, $price) : null;
    }

    /** "I want to get Rs X": fill the selling price that gives it */
    public function setFromWanted(int $variantId): void
    {
        $wanted = (int) round(((float) str_replace([',', "\u{20B9}"], '', (string) ($this->wanted[$variantId] ?? ''))) * 100);
        $listing = $this->pricingListing($variantId);
        if ($wanted <= 0 || $listing === null) {
            return;
        }
        $price = app(\App\Pricing\ListingPricer::class)->priceFor($listing, $wanted);
        if ($price === null) {
            $this->addError("sellerListings.{$variantId}.selling_price", 'Add the packed box size under Packing first.');

            return;
        }
        $this->sellerListings[$variantId]['selling_price'] = (string) ($price->customerPricePaise / 100);
    }

    protected function loadSellerListings(int $sellerId): void
    {
        $this->sellerListings = [];

        foreach ($this->product->variants as $variant) {
            $listing = $variant->listings->where('seller_profile_id', $sellerId)->first();

            $this->sellerListings[$variant->id] = [
                'id' => $listing ? $listing->id : null,
                'variant_id' => $variant->id,
                'variant_key' => $variant->variant_key,
                'upid' => $variant->upid,
                'sku' => $listing ? $listing->sku : '',
                'mrp' => $listing ? (string) $listing->mrpInRupees() : '',
                'selling_price' => $listing ? (string) $listing->sellingPriceInRupees() : '',
                'stock' => $listing ? (string) $listing->stock : '0',
                'status' => $listing ? $listing->status->value : 'active',
                'is_listed' => $listing !== null,
            ];
        }
    }

    public function saveListingOffers(): void
    {
        /** @var SellerProfile $seller */
        $seller = MerchantContext::merchant();

        $validator = new VariantOfferValidator();
        $validationResult = $validator->validateRows($this->sellerListings, $seller->id, $this->product, requireAtLeastOneActive: true);

        if (! empty($validationResult['errors'])) {
            foreach ($validationResult['errors'] as $key => $msg) {
                if ($key === 'general') {
                    $this->addError('general', $msg);
                } else {
                    $this->addError("sellerListings.{$key}", $msg);
                }
            }

            return;
        }

        $declarations = app(DeclarationService::class);
        if ($declarations->anyActive($validationResult['validRows']) && ! $declarations->isComplete($seller, $this->product)) {
            $this->addError('general', 'Save your declarations for this product below before keeping offers active.');

            return;
        }

        // Settlement pricing: shipping is worked out from the packed box. Once live an active offer needs one; before
        // that the seller saves as usual and is reminded to add it
        $missingBox = false;
        if (config('pricing.enabled')) {
            foreach ($this->product->variants as $variant) {
                $row = $this->sellerListings[$variant->id] ?? [];
                if (($row['status'] ?? '') === 'active' && trim((string) ($row['selling_price'] ?? '')) !== '' && ! \App\Pricing\ListingPricer::hasPacking($variant)) {
                    if (! config('pricing.live')) {
                        $missingBox = true;

                        continue;
                    }
                    $this->addError("sellerListings.{$variant->id}.selling_price", $this->isCreator
                        ? 'Add the packed box size and weight under Packing first.'
                        : 'The creator of this product has not added the packed box size yet.');

                    return;
                }
            }
        }

        $oldPrices = Listing::where('seller_profile_id', $seller->id)->whereIn('product_variant_id', $this->product->variants->pluck('id'))->pluck('selling_price', 'id');

        $syncService = new VariantSyncService();
        $syncService->sync($this->product, $seller, $validationResult['validRows']);

        // Settlement pricing: remember what the seller gets at each saved price, and log price changes
        $pricer = app(\App\Pricing\ListingPricer::class);
        Listing::with(['variant.product.vertical', 'sellerProfile'])->where('seller_profile_id', $seller->id)->whereIn('product_variant_id', $this->product->variants->pluck('id'))->get()
            ->each(fn (Listing $listing) => $pricer->remember($listing, (int) ($oldPrices[$listing->id] ?? $listing->selling_price), Auth::id()));

        $this->product->refresh();
        $this->loadVisibleCatalog();
        $this->loadSellerListings($seller->id);
        session()->flash('status', 'Your pricing, stock, and offer details updated successfully.');
        if ($missingBox) {
            session()->flash('packing_warning', $this->isCreator
                ? 'Saved. Please add the packed box size and weight under Packing: it will be needed when the new pricing starts.'
                : 'Saved. The creator of this product has not added the packed box size yet: it will be needed when the new pricing starts.');
        }
    }

    public function saveDeclarationCard(): void
    {
        $this->saveDeclaration($this->product);
        $this->declaration['confirmed'] = false;

        session()->flash('status', 'Your declarations for this product are saved.');
    }

    public function removeVariant(int $variantId): void
    {
        /** @var SellerProfile $seller */
        $seller = MerchantContext::merchant();

        try {
            $syncService = new VariantSyncService();
            $result = $syncService->removeVariant($this->product, $seller, $variantId, Auth::user());

            $this->product->refresh();
            $this->loadVisibleCatalog();
            $this->loadSellerListings($seller->id);
            session()->flash('status', $result['message']);
        } catch (\DomainException $e) {
            $this->addError('general', $e->getMessage());
        }
    }

    /**
     * Reject anything that is not a real photo as soon as it is uploaded, and clear the batch so it is never stored.
     */
    public function updatedNewImages(): void
    {
        try {
            $this->validateNewImages();
        } catch (ValidationException $e) {
            $this->newImages = [];

            throw $e;
        }
    }

    protected function validateNewImages(): void
    {
        $this->validate(
            ['newImages.*' => ProductImage::UPLOAD_RULES],
            collect(ProductImage::UPLOAD_MESSAGES)->mapWithKeys(fn ($message, $rule) => ["newImages.*.{$rule}" => $message])->all(),
        );
    }

    public function saveCatalogContent(): void
    {
        if (! $this->isCreator) {
            abort(403, 'Only the product creator can edit catalog specifications.');
        }

        $this->validate([
            'title' => ['required', 'string', 'min:5', 'max:255'],
            'description' => ['required', 'string', 'min:10', 'max:3000'],
            'brand_id' => ['required', 'exists:brands,id'],
            'generic_name' => ['required', 'string', 'min:2', 'max:120'],
            'net_quantity' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'net_quantity_unit' => ['required', Rule::enum(NetQuantityUnit::class)],
        ]);

        $declarations = [
            'generic_name' => trim($this->generic_name),
            'net_quantity' => $this->net_quantity,
            'net_quantity_unit' => $this->net_quantity_unit,
        ];

        $cleanHighlights = array_values(array_filter($this->highlights, fn ($h) => trim($h) !== ''));

        // Upload any new images
        if (! empty($this->newImages)) {
            $this->validateNewImages();
            foreach ($this->newImages as $idx => $img) {
                $path = $img->store('product-images', 'public');
                ProductImage::create([
                    'product_id' => $this->product->id,
                    'path' => $path,
                    'sort_order' => $idx + 10,
                    'is_primary' => false,
                    'status' => $this->product->qc_status === ProductQcStatus::Approved ? ProductImageStatus::PendingAdd : ProductImageStatus::Live,
                ]);
            }
            $this->newImages = [];
        }

        // A live product stays approved and on sale; the edit waits in pending_changes until QC approves it
        if ($this->product->qc_status === ProductQcStatus::Approved) {
            $this->product->update([
                'pending_changes' => [
                    'title' => $this->title,
                    'description' => $this->description,
                    'highlights' => $cleanHighlights,
                    'specs' => $this->specs,
                    'brand_id' => $this->brand_id,
                    ...$declarations,
                ],
                'edit_pending' => true,
                'edit_rejected_reason' => null,
            ]);

            session()->flash('status', 'Your changes are sent to QC. The current version stays live to customers until they are approved.');
        } else {
            // If Draft or Rejected, apply directly
            $this->product->update([
                'title' => $this->title,
                'description' => $this->description,
                'highlights' => $cleanHighlights,
                'specs' => $this->specs,
                'brand_id' => $this->brand_id,
                ...$declarations,
                'qc_status' => ProductQcStatus::QcPending,
                'qc_notes' => null,
            ]);

            session()->flash('status', 'Product updated and resubmitted for Admin QC review.');
        }

        $this->product->flagNeedsUpdate();

        // Sent to QC: nothing left to do here, so go back to My Products, where the message shows
        $this->redirect(route('seller.products.index'), navigate: true);
    }

    public function removeImage(int $imageId): void
    {
        abort_unless($this->isCreator, 403);
        $image = ProductImage::where('product_id', $this->product->id)->findOrFail($imageId);

        if ($this->product->qc_status === ProductQcStatus::Approved) {
            // Mark for removal upon next approval
            $image->update(['status' => ProductImageStatus::PendingRemove]);
            $this->product->update(['edit_pending' => true, 'edit_rejected_reason' => null]);
            session()->flash('status', 'Photo marked for removal. It stays on the live product until QC approves the change.');
        } else {
            $wasPrimary = $image->is_primary;
            $image->delete();
            if ($wasPrimary) {
                // Keep a main photo: the next live one takes over
                $this->product->images()->where('status', ProductImageStatus::Live)->first()?->update(['is_primary' => true]);
            }
            session()->flash('status', 'Image deleted.');
        }

        $this->product->refresh();
    }

    /**
     * The photo shown first on the product page and on product cards. Only a live (already approved)
     * photo can be made main, so the change shows straight away without a new QC review.
     */
    public function makePrimaryImage(int $imageId): void
    {
        abort_unless($this->isCreator, 403);

        $image = ProductImage::where('product_id', $this->product->id)
            ->whereNull('product_variant_id')
            ->where('status', ProductImageStatus::Live)
            ->findOrFail($imageId);

        DB::transaction(function () use ($image) {
            ProductImage::where('product_id', $this->product->id)->whereKeyNot($image->id)->update(['is_primary' => false]);
            $image->update(['is_primary' => true]);
        });

        session()->flash('status', 'Main photo changed. It shows first on your product page now.');
        $this->product->refresh();
    }

    public function getFeePreview(float|int|string $price, ?int $verticalId = null, ?float $weightKg = null): ?\App\Fees\DTOs\FeeBreakdownDto
    {
        $priceFloat = (float) $price;
        if ($priceFloat <= 0) {
            return null;
        }

        $calculator = app(\App\Fees\Contracts\FeeCalculatorInterface::class);
        $profile = MerchantContext::merchant();

        $weightGrams = $weightKg !== null ? (int) round($weightKg * 1000) : null;

        $input = new \App\Fees\DTOs\FeeQuoteInput(
            pricePaise: (int) round($priceFloat * 100),
            productGstRate: (float) (\App\Models\Vertical::whereKey($verticalId ?? $this->product->vertical_id)->value('gst_rate') ?? 12.0),
            verticalId: $verticalId,
            weightGrams: $weightGrams,
            sellerPickupState: $profile?->pickup_state,
            sellerPickupPincode: $profile?->pickup_postal_code,
            deliveryState: null,
            deliveryPincode: null,
            paymentMethod: 'cod',
            sellerHasPan: ! empty($profile?->pan),
            effectiveDate: now(),
            qty: 1,
        );

        try {
            return $calculator->quote($input);
        } catch (\Throwable $e) {
            return null;
        }
    }
}; ?>

<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <div class="flex items-center gap-2 text-xs text-zinc-500">
                <a href="{{ route('seller.dashboard') }}" wire:navigate class="hover:underline">Dashboard</a>
                <span>›</span>
                <span>{{ $product->vertical->name }}</span>
                <span>›</span>
                <span class="font-semibold text-zinc-900 dark:text-white">{{ $product->title }}</span>
            </div>
            <h2 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Edit Product</h2>
        </div>

        <div>
            <span class="inline-flex items-center rounded-full px-3 py-1 text-xs font-semibold {{ $product->qc_status === ProductQcStatus::Approved ? 'bg-green-50 text-green-700 dark:bg-green-950 dark:text-green-300 border border-green-200' : ($product->qc_status === ProductQcStatus::QcPending ? 'bg-amber-50 text-amber-700 dark:bg-amber-950 dark:text-amber-300 border border-amber-200' : 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300') }}">
                Status: {{ $product->qc_status->label() }}
            </span>
        </div>
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-900/50 dark:bg-green-950/30 dark:text-green-300">
            {{ session('status') }}
        </div>
    @endif

    <!-- Needs Update Banner -->
    @if ($product->needs_update)
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-200 space-y-2">
            <div class="flex items-center gap-2 font-bold text-sm text-amber-800 dark:text-amber-300">
                <svg class="size-5 shrink-0 text-amber-600 dark:text-amber-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                </svg>
                Action Required: This product needs updates before it can be listed or approved
            </div>
            <p class="text-xs text-amber-700 dark:text-amber-300">
                The following variant integrity issues were detected and must be corrected:
            </p>
            <ul class="list-disc list-inside space-y-1 font-medium">
                @foreach ($product->needs_update_reason ?? [] as $issue)
                    <li>{{ $issue['message'] ?? 'Variant issue detected' }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <!-- A live product's edit waiting for QC, or the reason QC turned the last one down -->
    @if ($product->hasPendingEdit())
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-xs text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-amber-200" data-test="edit-pending-note">
            <strong class="font-bold">Your changes are waiting for QC.</strong> Customers still see and buy the current version until they are approved.
        </div>
    @elseif ($product->qc_status === ProductQcStatus::Approved && $product->edit_rejected_reason)
        <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-xs text-red-800 dark:border-red-900/50 dark:bg-red-950/30 dark:text-red-300" data-test="edit-rejected-note">
            <strong class="font-bold">Your last changes were not approved:</strong> {{ $product->edit_rejected_reason }} The live product was not changed.
        </div>
    @endif

    <!-- Rejection Notes Alert -->
    @if ($product->qc_status === ProductQcStatus::Rejected && $product->qc_notes)
        <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-xs text-red-800 dark:border-red-900/50 dark:bg-red-950/30 dark:text-red-300">
            <strong class="font-bold">Admin QC Feedback:</strong> {{ $product->qc_notes }}
        </div>
    @endif

    <!-- Non-Creator Info Alert -->
    @if (! $isCreator)
        <div class="rounded-xl border border-blue-200 bg-blue-50 p-4 text-xs text-blue-800 dark:border-blue-900/50 dark:bg-blue-950/30 dark:text-blue-300">
            <strong>Shared Catalog Product:</strong> You are editing your selling offers (price, stock, SKU) for this product. Universal catalog details are managed by the original creator.
        </div>
    @endif

    @if (config('pricing.enabled'))
        @if (session('packing_warning'))
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-amber-200" data-test="packing-warning">{{ session('packing_warning') }}</div>
        @endif
        <!-- PACKING: the packed box each variant ships in (settlement pricing, docs/prompts/settlement-pricing.md) -->
        <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-4" data-test="packing-card">
            <div>
                <h3 class="text-base font-bold text-zinc-900 dark:text-white">Packing</h3>
                <p class="text-xs text-zinc-500">The box you ship in, measured outside, and its weight with the item inside. Couriers charge by size or weight, whichever is more, so a smaller box means a lower price.</p>
            </div>
            @if ($isCreator)
                <form wire:submit="savePacking" class="space-y-3">
                    @foreach ($this->product->variants as $variant)
                        <div class="grid grid-cols-2 gap-2 sm:grid-cols-5 sm:items-end" data-test="packing-row">
                            <div class="col-span-2 sm:col-span-1 text-xs font-mono text-zinc-700 dark:text-zinc-300">{{ $variant->variant_key }}</div>
                            <label class="text-[11px] text-zinc-500">Weight (g)
                                <input wire:model="packing.{{ $variant->id }}.grams" type="number" min="10" class="mt-0.5 w-full rounded-md border border-zinc-300 px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                            </label>
                            @foreach (['length' => 'Length', 'width' => 'Width', 'height' => 'Height'] as $side => $sideLabel)
                                <label class="text-[11px] text-zinc-500">{{ $sideLabel }} (cm)
                                    <input wire:model="packing.{{ $variant->id }}.{{ $side }}" type="number" min="1" class="mt-0.5 w-full rounded-md border border-zinc-300 px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                </label>
                            @endforeach
                        </div>
                        @foreach (['grams', 'length', 'width', 'height'] as $field)
                            @error("packing.{$variant->id}.{$field}") <p class="text-[10px] text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                        @endforeach
                    @endforeach
                    <div class="flex justify-end">
                        <button type="submit" data-test="save-packing-btn" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900">Save packing</button>
                    </div>
                </form>
            @else
                <ul class="text-xs text-zinc-600 dark:text-zinc-300 space-y-1">
                    @foreach ($this->product->variants as $variant)
                        @php
                            $p = $packing[$variant->id] ?? [];
                        @endphp
                        <li><span class="font-mono">{{ $variant->variant_key }}</span>: {{ ($p['length'] ?? '') !== '' ? $p['length'].' x '.$p['width'].' x '.$p['height'].' cm, '.$p['grams'].' g' : 'not added yet by the product creator' }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    <!-- PART 1: SELLER LISTING OFFERS (Price, Stock, SKU) -->
    <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-4">
        <div>
            <h3 class="text-base font-bold text-zinc-900 dark:text-white">Your Listing Offers & Inventory</h3>
            <p class="text-xs text-zinc-500">Price and stock changes take effect immediately without requiring catalog QC.</p>
        </div>

        <form wire:submit="saveListingOffers" class="space-y-4">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-zinc-50 text-zinc-500 uppercase dark:bg-zinc-800/50">
                        <tr>
                            <th class="px-3 py-2">Variant / UPID</th>
                            <th class="px-3 py-2">Seller SKU *</th>
                            <th class="px-3 py-2">MRP (₹) *</th>
                            <th class="px-3 py-2">Selling Price (₹) *</th>
                            <th class="px-3 py-2">Stock *</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="px-3 py-2 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                        @php
                            $flaggedVariantIds = collect($product->needs_update_reason ?? [])->pluck('variant_id')->filter()->map(fn ($id) => (int) $id)->all();
                        @endphp
                        @foreach ($sellerListings as $vId => $listing)
                            @php
                                $hasIssue = in_array((int) $vId, $flaggedVariantIds, true);
                            @endphp
                            <tr wire:key="offer-{{ $vId }}" class="{{ $hasIssue ? 'bg-amber-50/70 dark:bg-amber-950/40 border-l-4 border-amber-500' : 'hover:bg-zinc-50 dark:hover:bg-zinc-800/50' }}">
                                <td class="px-3 py-2">
                                    <div class="font-mono font-medium text-zinc-900 dark:text-white">{{ $listing['variant_key'] }}</div>
                                    <div class="font-mono text-[10px] text-zinc-400">{{ $listing['upid'] }}</div>
                                    @if ($hasIssue)
                                        <span class="inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-semibold bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200 mt-1">Issue Flagged</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2">
                                    <input wire:model="sellerListings.{{ $vId }}.sku" type="text"
                                           class="w-36 rounded-md border border-zinc-300 px-2 py-1 text-xs font-mono dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                    @error("sellerListings.{$vId}.sku") <p class="text-[10px] text-red-600 dark:text-red-400 mt-0.5">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-3 py-2">
                                    <input wire:model="sellerListings.{{ $vId }}.mrp" type="number" step="0.01" min="1"
                                           class="w-24 rounded-md border border-zinc-300 px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                    @error("sellerListings.{$vId}.mrp") <p class="text-[10px] text-red-600 dark:text-red-400 mt-0.5">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-3 py-2">
                                    <input wire:model.live.debounce.300ms="sellerListings.{{ $vId }}.selling_price" type="number" step="0.01" min="1"
                                           class="w-24 rounded-md border border-zinc-300 px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                    @error("sellerListings.{$vId}.selling_price") <p class="text-[10px] text-red-600 dark:text-red-400 mt-0.5">{{ $message }}</p> @enderror

                                    @php
                                        $vPrice = $sellerListings[$vId]['selling_price'] ?? 0;
                                        $vWeight = $variant->weight ?? null;
                                        $vPreview = config('pricing.enabled') ? null : $this->getFeePreview($vPrice, $this->product->vertical_id, $vWeight);
                                        $vYouGet = config('pricing.enabled') ? $this->youGet($vId) : null;
                                    @endphp
                                    @if (config('pricing.enabled'))
                                        <div class="mt-1 space-y-1" data-test="you-get-{{ $vId }}">
                                            @if ($vYouGet)
                                                <div class="text-[10px] font-semibold text-emerald-700 dark:text-emerald-400">You get {{ '₹'.number_format($vYouGet->settlementPaise / 100, 2) }}</div>
                                                <div class="text-[10px] text-zinc-400">after ₹{{ number_format($vYouGet->shippingPaise / 100, $vYouGet->shippingPaise % 100 === 0 ? 0 : 2) }} shipping fee{{ config('pricing.live') ? '' : ' (from launch)' }}</div>
                                            @endif
                                            <div class="flex items-center gap-1">
                                                <input wire:model="wanted.{{ $vId }}" type="text" inputmode="decimal" placeholder="I want ₹" aria-label="I want to get"
                                                       class="w-20 rounded-md border border-zinc-300 px-1.5 py-0.5 text-[10px] dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                                <button type="button" wire:click="setFromWanted({{ $vId }})" class="text-[10px] font-semibold text-sky-700 hover:underline dark:text-sky-400" data-test="set-from-wanted-{{ $vId }}">Set price</button>
                                            </div>
                                        </div>
                                    @endif
                                    @if ($vPreview)
                                        <div x-data="{ open: false }" class="mt-1">
                                            <div class="flex items-center gap-1 text-[10px] text-emerald-600 dark:text-emerald-400 font-semibold">
                                                <span>≈ {{ $vPreview->netPayout->format() }}</span>
                                                <button type="button" @click="open = !open" class="text-zinc-400 hover:text-zinc-600 font-normal underline">(?)</button>
                                            </div>
                                            <div x-show="open" x-cloak class="absolute z-20 mt-1 w-48 rounded-lg border border-zinc-200 bg-white p-2 text-[10px] shadow-lg space-y-1 text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                                                <div class="flex justify-between"><span>Commission:</span><span class="text-red-600">-{{ $vPreview->commission->format() }}</span></div>
                                                <div class="flex justify-between"><span>Closing Fee:</span><span class="text-red-600">-{{ $vPreview->closingFee->format() }}</span></div>
                                                <div class="flex justify-between"><span>Shipping:</span><span class="text-red-600">-{{ $vPreview->shippingFee->format() }}</span></div>
                                                <div class="flex justify-between"><span>Taxes:</span><span class="text-red-600">-{{ $vPreview->gstOnFees->add($vPreview->tcs, $vPreview->tds)->format() }}</span></div>
                                                <div class="border-t pt-0.5 text-[9px] text-zinc-400 italic">Final amount depends on delivery location.</div>
                                            </div>
                                        </div>
                                    @endif
                                </td>
                                <td class="px-3 py-2">
                                    <input wire:model="sellerListings.{{ $vId }}.stock" type="number" min="0"
                                           class="w-20 rounded-md border border-zinc-300 px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                    @error("sellerListings.{$vId}.stock") <p class="text-[10px] text-red-600 dark:text-red-400 mt-0.5">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-3 py-2">
                                    <select wire:model="sellerListings.{{ $vId }}.status"
                                            class="rounded-md border border-zinc-300 px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white">
                                        <option value="active">Active</option>
                                        <option value="inactive">Inactive</option>
                                    </select>
                                </td>
                                <td class="px-3 py-2 text-right">
                                    <button type="button" wire:click="removeVariant({{ $vId }})"
                                            wire:confirm="Removing this variant listing will deactivate it and hide it from customers. Are you sure you want to proceed?"
                                            class="text-zinc-400 hover:text-red-600 transition p-1" title="Remove variant offer">
                                        <svg class="size-4 inline" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                        </svg>
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @error('general')
                <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-xs text-red-700 dark:border-red-900/50 dark:bg-red-950/30 dark:text-red-300">
                    {{ $message }}
                </div>
            @enderror

            <div class="flex justify-end pt-3">
                <button type="submit" data-test="save-offers-btn" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 transition shadow-xs">
                    Save Offers & Stock
                </button>
            </div>
        </form>
    </div>

    <!-- PART 1B: THIS SELLER'S DECLARATIONS -->
    <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-4" data-test="declarations-card">
        <div>
            <h3 class="text-base font-bold text-zinc-900 dark:text-white">Your declarations for this product</h3>
            <p class="text-xs text-zinc-500">Customers see these by law. They apply to all your offers on this product and take effect immediately without QC.</p>
        </div>

        <form wire:submit="saveDeclarationCard" class="space-y-4">
            <x-declaration-form :declaration="$declaration" :requires-bis="(bool) $product->vertical?->requires_bis" :requires-fssai="(bool) $product->vertical?->requires_fssai" />

            <div class="flex justify-end">
                <button type="submit" data-test="save-declaration-btn" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100 transition shadow-xs">
                    Save Declarations
                </button>
            </div>
        </form>
    </div>

    <!-- PART 2: CATALOG SPECIFICATIONS (Only visible/editable for creator) -->
    @if ($isCreator)
        <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-6">
            <div>
                <h3 class="text-base font-bold text-zinc-900 dark:text-white">Catalog Details & Specifications</h3>
                <p class="text-xs text-zinc-500">
                    @if ($product->qc_status === ProductQcStatus::Approved)
                        Changes made here will be placed in pending QC; the current live catalog content stays visible until approved.
                    @else
                        Edits will be submitted for Admin QC review upon saving.
                    @endif
                </p>
            </div>

            <form wire:submit="saveCatalogContent" class="space-y-4">
                <div>
                    <label class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Product Title *</label>
                    <input wire:model="title" type="text" required
                           class="mt-1 block w-full rounded-lg border border-zinc-300 px-3 py-2 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                    @error('title') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Description *</label>
                    <textarea wire:model="description" rows="3" required
                              class="mt-1 block w-full rounded-lg border border-zinc-300 px-3 py-2 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"></textarea>
                    @error('description') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <label class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Generic Name *</label>
                        <input wire:model="generic_name" type="text" required maxlength="120" placeholder="e.g. Action figure"
                               class="mt-1 block w-full rounded-lg border border-zinc-300 px-3 py-2 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('generic_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Net Quantity *</label>
                        <input wire:model="net_quantity" type="number" step="any" min="0" required placeholder="e.g. 1"
                               class="mt-1 block w-full rounded-lg border border-zinc-300 px-3 py-2 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('net_quantity') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Unit *</label>
                        <select wire:model="net_quantity_unit" required
                                class="mt-1 block w-full rounded-lg border border-zinc-300 px-3 py-2 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white">
                            @foreach (NetQuantityUnit::cases() as $unit)
                                <option value="{{ $unit->value }}">{{ $unit->label() }}</option>
                            @endforeach
                        </select>
                        @error('net_quantity_unit') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>

                <!-- Existing Images -->
                <div>
                    <label class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Product Images</label>
                    <p class="mt-0.5 text-[11px] text-zinc-500 dark:text-zinc-400">The main photo shows first on your product page and in search results.</p>
                    <div class="mt-2 flex flex-wrap gap-3">
                        @foreach ($product->images as $img)
                            <div class="w-20" wire:key="img-{{ $img->id }}">
                                <div class="relative group size-20 rounded-lg border overflow-hidden {{ $img->is_primary ? 'border-emerald-500 ring-2 ring-emerald-500/40' : 'border-zinc-200 dark:border-zinc-700' }}">
                                    <img src="{{ $img->url() }}" alt="Image" class="size-full object-cover" />
                                    <button wire:click="removeImage({{ $img->id }})" type="button"
                                            class="absolute top-1 right-1 size-5 bg-red-600 text-white rounded-full flex items-center justify-center text-[10px] opacity-0 group-hover:opacity-100 transition">
                                        ✕
                                    </button>
                                    @if ($img->is_primary)
                                        <span class="absolute top-1 left-1 rounded bg-emerald-600 px-1 py-px text-[8px] font-bold text-white">Main</span>
                                    @endif
                                    @if ($img->status === ProductImageStatus::PendingAdd)
                                        <span class="absolute bottom-0 inset-x-0 bg-amber-500 text-zinc-900 text-[8px] text-center font-bold">Pending Add</span>
                                    @elseif ($img->status === ProductImageStatus::PendingRemove)
                                        <span class="absolute bottom-0 inset-x-0 bg-red-500 text-white text-[8px] text-center font-bold">Pending Remove</span>
                                    @endif
                                </div>
                                @if ($isCreator && ! $img->is_primary && $img->product_variant_id === null && $img->status === ProductImageStatus::Live)
                                    <button type="button" wire:click="makePrimaryImage({{ $img->id }})" data-test="make-main-{{ $img->id }}"
                                            class="mt-1 w-full text-center text-[11px] font-medium text-emerald-700 hover:underline dark:text-emerald-400">
                                        Make main
                                    </button>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    <input wire:model="newImages" type="file" multiple accept="image/jpeg,image/png,image/webp" class="mt-3 block text-xs text-zinc-500" />
                    @foreach (collect($errors->get('newImages.*'))->flatten()->unique() as $message)
                        <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                    @endforeach
                </div>

                <div class="flex justify-end pt-3">
                    <button type="submit" data-test="save-catalog-btn" class="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-700 transition shadow-xs">
                        Save & Submit Content to QC
                    </button>
                </div>
            </form>
        </div>
    @endif
</div>

