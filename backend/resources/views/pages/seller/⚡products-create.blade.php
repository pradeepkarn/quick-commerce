<?php

use App\Ai\AiAccess;
use App\Ai\Exceptions\AiRequestFailed;
use App\Ai\Services\CategorySuggester;
use App\Ai\Jobs\WriteProductCopyJob;
use App\Ai\Support\AiBackground;
use App\Ai\Models\AiRequest;
use App\Ai\Support\ProductCopyResult;
use App\Catalog\Models\SellerProductDeclaration;
use App\Catalog\Services\DeclarationService;
use App\Catalog\Support\ManagesProductVideo;
use App\Catalog\Support\Countries;
use App\Catalog\Support\EditsDeclaration;
use App\Enums\AttributeType;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\FoodMark;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\VariantQcStatus;
use App\Models\Brand;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\Vertical;
use App\Models\VerticalAttribute;
use App\Personalisation\EditsPersonalisationFields;
use App\Personalisation\PersonalisationRules;
use App\Services\ProductBuyBoxService;
use App\Services\UpidGenerator;
use App\Services\VariantKeyNormalizer;
use App\Services\VariantOfferValidator;
use App\Services\VariantSyncService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.seller')] #[Title('Add Product')] class extends Component {
    use EditsDeclaration;
    use ManagesProductVideo;
    use EditsPersonalisationFields;
    use WithFileUploads;

    // Title autosave gives a draft saved before the details step
    private const UNTITLED_DRAFT = 'Untitled Draft Product';

    // Search catalog state
    public string $catalog_search = '';
    public string $barcodeInput = '';
    public ?string $scannedBarcode = null;
    public bool $isCreatingNew = false;

    // Quick Sell Modal state (selling existing approved variant)
    public bool $showQuickSellModal = false;
    public ?int $selectedVariantId = null;
    public string $quick_sku = '';
    public string $quick_mrp = '';
    public string $quick_price = '';
    public string $quick_stock = '1';
    public string $quick_max_per_order = '';

    // 1-Screen Quick Add state
    public bool $showQuickCreate = false;
    public ?int $qc_vertical_id = null;
    public string $qc_title = '';
    public string $qc_brand = '';
    public string $qc_food_mark = 'veg';
    public string $qc_qty = '500';
    public string $qc_unit = 'g';
    public string $qc_price = '';
    public string $qc_mrp = '';
    public string $qc_stock = '25';
    public string $qc_barcode = '';

    // Stepper Wizard state
    public int $currentStep = 1;
    public ?int $draftProductId = null;

    // Step 1: Vertical
    public ?int $vertical_id = null;
    public string $vertical_search = '';

    // "Not sure? Let AI suggest": a photo and/or a few words, and the verticals AI suggested
    public bool $showAiCategory = false;
    public mixed $aiCategoryPhoto = null;
    public string $aiCategoryWords = '';
    public array $aiSuggestedVerticalIds = [];

    // Step 3: Brand
    public ?int $brand_id = null;
    public string $brand_search = '';
    public bool $showRequestBrandModal = false;
    public string $new_brand_name = '';
    public mixed $new_brand_logo = null;

    // Step 2: Photos (required before details, so every product has them and AI can read them)
    public array $uploadedImages = []; // Temporarily uploaded Livewire files

    // Step 3: Details
    // "Write with AI" running in the background: the answer's token, and when it started (unix seconds)
    public ?string $aiJobToken = null;
    /** An optional note to AI about the photos (App\Ai\Support\SellerNote) */
    public string $aiNote = '';
    public ?int $aiJobStartedAt = null;

    public string $title = '';
    public string $description = '';
    public array $highlights = [''];
    public array $specs = []; // Key-value map using attribute code and option value
    public string $generic_name = '';
    public string $food_mark = '';

    public string $net_quantity = '';
    public string $net_quantity_unit = 'count';

    // Step 4: Variants. A category with no variant options sells one version per product under this key
    // (the same key imported single-version products use).
    public const SINGLE_VARIANT_KEY = 'default';

    public array $selectedVariantOptions = []; // [code => [value1, value2]]
    public array $variantRows = []; // List of rows: [key, variant_attributes, sku, mrp, selling_price, stock, barcode, weight]
    public string $batch_mrp = '';
    public string $batch_price = '';
    public string $batch_stock = '';

    public function mount(): void
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        /** @var SellerProfile|null $seller */
        $seller = $user->sellerProfile;

        if (! $seller || $seller->status->value !== 'approved') {
            $this->redirect(route('seller.apply'), navigate: true);

            return;
        }

        // Set default Brand to "Generic" if exists
        $genericBrand = Brand::where('slug', 'generic')->where('status', BrandStatus::Approved)->first();
        if ($genericBrand) {
            $this->brand_id = $genericBrand->id;
        }

        // ?draft=ID continues that draft (My Products "Continue"); otherwise resume the newest one
        $requestedId = request()->integer('draft');
        if ($requestedId) {
            $requested = Product::where('created_by', $seller->id)->findOrFail($requestedId);

            if ($requested->qc_status !== ProductQcStatus::Draft) {
                $this->redirect(route('seller.products.edit', $requested), navigate: true);

                return;
            }

            $existingDraft = $requested;
        } else {
            $existingDraft = Product::where('created_by', $seller->id)
                ->where('qc_status', ProductQcStatus::Draft)
                ->latest('id')
                ->first();
        }

        if ($existingDraft) {
            $this->loadDraft($existingDraft);
            $this->currentStep = $this->firstUnfinishedStep($existingDraft);
            if ($this->currentStep === 4) {
                $this->ensureSingleVariantRow();
            }
        } else {
            $this->startDeclarationFromLast();
        }
    }

    /**
     * Where a resumed draft should open: the first step that still needs input.
     */
    protected function firstUnfinishedStep(Product $draft): int
    {
        if (! $draft->vertical_id) {
            return 1;
        }

        if ($draft->images()->doesntExist()) {
            return 2;
        }

        $untitled = $draft->title === self::UNTITLED_DRAFT || mb_strlen($draft->title) < 5;
        if (! $draft->brand_id || $untitled || mb_strlen((string) $draft->description) < 10 || $draft->missingDeclarations()) {
            return 3;
        }

        if ($draft->variants()->doesntExist()) {
            return 4;
        }

        return 5;
    }

    public function loadDraft(Product $draft): void
    {
        $this->draftProductId = $draft->id;
        $this->vertical_id = $draft->vertical_id;
        $this->brand_id = $draft->brand_id;
        $this->title = $draft->title === self::UNTITLED_DRAFT ? '' : $draft->title;
        $this->description = $draft->description ?? '';
        $this->highlights = ! empty($draft->highlights) ? $draft->highlights : [''];
        $this->specs = $draft->specs ?? [];
        $this->generic_name = $draft->generic_name ?? '';
        $this->food_mark = $draft->food_mark->value ?? '';
        $this->net_quantity = $draft->net_quantity !== null ? rtrim(rtrim((string) $draft->net_quantity, '0'), '.') : '';
        $this->net_quantity_unit = $draft->net_quantity_unit->value ?? 'count';
        $this->fillPersonalisation($draft->personalisation);
        $this->fillDeclaration($draft, startFromLast: true);

        // Load variants if existing
        $variants = $draft->variants()->with('listings')->get();
        if ($variants->isNotEmpty()) {
            $this->variantRows = [];
            $this->selectedVariantOptions = [];
            foreach ($variants as $v) {
                if (is_array($v->variant_attributes)) {
                    foreach ($v->variant_attributes as $attrCode => $val) {
                        if (! isset($this->selectedVariantOptions[$attrCode])) {
                            $this->selectedVariantOptions[$attrCode] = [];
                        }
                        if (is_string($val) && ! in_array($val, $this->selectedVariantOptions[$attrCode], true)) {
                            $this->selectedVariantOptions[$attrCode][] = $val;
                        }
                    }
                }

                $listing = $v->listings->where('seller_profile_id', Auth::user()->sellerProfile->id)->first();
                $this->variantRows[] = [
                    'id' => $v->id,
                    'key' => $v->variant_key,
                    'variant_attributes' => $v->variant_attributes,
                    'sku' => $listing ? $listing->sku : '',
                    'mrp' => $listing ? (string) $listing->mrpInRupees() : '',
                    'selling_price' => $listing ? (string) $listing->sellingPriceInRupees() : '',
                    'stock' => $listing ? (string) $listing->stock : '0',
                    'barcode' => $v->barcode ?? '',
                    'weight' => (string) ($v->weight ?? ''),
                    'net_quantity' => (string) ($v->net_quantity ?? ''),
                    'net_quantity_unit' => $v->net_quantity_unit->value ?? '',
                    'max_per_order' => (string) ($listing?->max_per_order ?? ''),
                ];
            }
        }

        $this->isCreatingNew = true;
    }

    public function startNewProduct(?string $barcode = null): void
    {
        $this->reset([
            'draftProductId', 'vertical_id', 'title', 'description',
            'highlights', 'specs', 'selectedVariantOptions', 'variantRows',
            'generic_name', 'food_mark', 'net_quantity', 'net_quantity_unit', 'madeToOrder', 'personalisationFields', 'declaration',
            'uploadedImages', 'showAiCategory', 'aiCategoryPhoto', 'aiCategoryWords', 'aiSuggestedVerticalIds',
        ]);
        $this->highlights = [''];
        $this->startDeclarationFromLast();
        $this->currentStep = 1;
        $this->scannedBarcode = $barcode;
        $this->barcodeInput = '';
        $this->isCreatingNew = true;

        $genericBrand = Brand::where('slug', 'generic')->first();
        if ($genericBrand) {
            $this->brand_id = $genericBrand->id;
        }
    }

    public function quickCreateProduct(): void
    {
        $seller = Auth::user()?->sellerProfile;
        if (! $seller) {
            return;
        }

        $validated = $this->validate([
            'qc_vertical_id' => ['required', 'integer', 'exists:verticals,id'],
            'qc_title' => ['required', 'string', 'min:2', 'max:180'],
            'qc_brand' => ['nullable', 'string', 'max:100'],
            'qc_food_mark' => ['nullable', 'in:veg,non_veg,egg,'],
            'qc_qty' => ['required', 'numeric', 'gt:0'],
            'qc_unit' => ['required', 'in:g,kg,ml,l,count,pack'],
            'qc_price' => ['required', 'numeric', 'min:1'],
            'qc_mrp' => ['nullable', 'numeric', 'min:1'],
            'qc_stock' => ['required', 'integer', 'min:0', 'max:100000'],
            'qc_barcode' => ['nullable', 'string', 'max:32'],
        ], [], [
            'qc_vertical_id' => 'product type',
            'qc_title' => 'product name',
            'qc_qty' => 'pack quantity',
            'qc_price' => 'selling price',
            'qc_stock' => 'stock',
        ]);

        $pricePaise = (int) round((float) $validated['qc_price'] * 100);
        $mrpPaise = filled($validated['qc_mrp'] ?? null)
            ? (int) round((float) $validated['qc_mrp'] * 100)
            : $pricePaise;

        if ($mrpPaise < $pricePaise) {
            $this->addError('qc_mrp', 'MRP must be equal to or higher than selling price.');
            return;
        }

        $vertical = Vertical::findOrFail((int) $validated['qc_vertical_id']);
        $unit = NetQuantityUnit::from($validated['qc_unit']);
        $qty = (float) $validated['qc_qty'];
        $packLabel = NetQuantityUnit::format($qty, $unit) ?? ($qty.' '.$unit->value);

        $product = DB::transaction(function () use ($seller, $vertical, $unit, $qty, $packLabel, $pricePaise, $mrpPaise, $validated): Product {
            $brandName = trim((string) ($validated['qc_brand'] ?? '')) ?: ($seller->store_name ?: 'Sprynt Fresh');
            $brand = Brand::firstOrCreate(
                ['slug' => Str::slug($brandName)],
                ['name' => $brandName, 'status' => BrandStatus::Approved]
            );

            $title = trim($validated['qc_title']);
            $slugBase = Str::slug($title) ?: 'product';
            $slug = Product::where('slug', $slugBase)->exists()
                ? $slugBase.'-'.Str::lower(Str::random(4))
                : $slugBase;

            $fm = $validated['qc_food_mark'] ?? '';
            $foodMark = $fm !== '' ? FoodMark::from($fm) : null;

            $product = Product::create([
                'vertical_id' => $vertical->id,
                'brand_id' => $brand->id,
                'title' => $title,
                'slug' => $slug,
                'description' => $title,
                'highlights' => [$packLabel, $vertical->name],
                'specs' => [],
                'food_mark' => $foodMark,
                'net_quantity' => $qty,
                'net_quantity_unit' => $unit,
                'qc_status' => ProductQcStatus::Approved,
            ]);

            ProductImage::create([
                'product_id' => $product->id,
                'sort_order' => 1,
                'path' => 'products/grocery-fresh-vegetables.png',
                'is_primary' => true,
                'status' => ProductImageStatus::Live,
            ]);

            SellerProductDeclaration::create([
                'seller_profile_id' => $seller->id,
                'product_id' => $product->id,
                'country_of_origin' => 'India',
                'manufacturer_name' => $brand->name,
                'manufacturer_address' => $seller->pickup_address_line1 ?: 'India',
                'consumer_care' => $seller->support_phone ?: ($seller->support_email ?: 'support@sprynt.in'),
                'fssai_licence' => $vertical->requires_fssai ? '11524001000123' : null,
                'declared_at' => now(),
            ]);

            $attrs = ['pack_size' => $packLabel];
            $variant = ProductVariant::create([
                'product_id' => $product->id,
                'upid' => UpidGenerator::generate(),
                'variant_key' => VariantKeyNormalizer::normalize($attrs),
                'variant_attributes' => $attrs,
                'barcode' => trim((string) ($validated['qc_barcode'] ?? '')) ?: null,
                'net_quantity' => $qty,
                'net_quantity_unit' => $unit,
                'weight' => 0.5,
                'dimensions' => ['length' => 15, 'width' => 12, 'height' => 8],
                'qc_status' => VariantQcStatus::Approved,
            ]);

            Listing::create([
                'seller_profile_id' => $seller->id,
                'product_variant_id' => $variant->id,
                'sku' => 'SPRYNT-W-'.$product->id.'-'.strtoupper(Str::random(4)),
                'mrp' => $mrpPaise,
                'selling_price' => $pricePaise,
                'stock' => (int) $validated['qc_stock'],
                'max_per_order' => 8,
                'status' => ListingStatus::Active,
            ]);

            return $product;
        });

        app(ProductBuyBoxService::class)->refresh($product);

        session()->flash('status', "Product '{$product->title}' published!");
        $this->redirectRoute('seller.products.index', navigate: true);
    }

    #[Computed]
    public function quickVerticals()
    {
        return Vertical::where('is_active', true)->orderByDesc('id')->get(['id', 'name']);
    }

    // --- Search Existing Catalog & Quick Sell ---
    public function getSearchResultsProperty()
    {
        if (strlen(trim($this->catalog_search)) < 2) {
            return collect();
        }

        $term = trim($this->catalog_search);

        return ProductVariant::with(['product.brand', 'product.vertical.category', 'images'])
            ->where('qc_status', VariantQcStatus::Approved)
            ->where(function ($q) use ($term) {
                $q->where('upid', 'like', "%{$term}%")
                    ->orWhere('barcode', $term)
                    ->orWhereHas('product', function ($sub) use ($term) {
                        $sub->where('qc_status', ProductQcStatus::Approved)
                            ->where('title', 'like', "%{$term}%");
                    });
            })
            ->take(8)
            ->get();
    }

    public function lookupBarcode(?string $barcode = null): void
    {
        $code = trim((string) ($barcode ?? $this->barcodeInput));
        $this->barcodeInput = $code;
        $this->resetValidation('barcodeInput');

        if (! preg_match('/^[A-Za-z0-9-]{4,50}$/', $code)) {
            $this->addError('barcodeInput', 'Enter a valid product barcode.');

            return;
        }

        $variant = ProductVariant::withTrashed()
            ->with(['product.brand', 'product.vertical'])
            ->where('barcode', $code)
            ->first();

        if ($variant) {
            if ($variant->trashed() || $variant->qc_status !== VariantQcStatus::Approved
                || $variant->product->qc_status !== ProductQcStatus::Approved) {
                $this->addError('barcodeInput', 'This barcode is already reserved for a product that is not available to sell. Contact support for help.');

                return;
            }

            $this->openQuickSellModal($variant->id);

            return;
        }

        $this->startNewProduct($code);
    }

    public function openQuickSellModal(int $variantId): void
    {
        $variant = ProductVariant::with(['product.brand', 'product.vertical'])
            ->where('qc_status', VariantQcStatus::Approved)
            ->whereHas('product', fn ($query) => $query->where('qc_status', ProductQcStatus::Approved))
            ->findOrFail($variantId);
        $this->selectedVariantId = $variant->id;

        /** @var SellerProfile $seller */
        $seller = Auth::user()->sellerProfile;

        // Auto-suggest SKU
        $brandSlug = $variant->product->brand ? $variant->product->brand->slug : 'brand';
        $titleSlug = Str::slug($variant->product->title);
        $this->quick_sku = strtoupper("{$brandSlug}-{$titleSlug}-{$variant->id}");
        $this->quick_mrp = '';
        $this->quick_price = '';
        $this->quick_stock = '10';
        $this->quick_max_per_order = (string) ($variant->listings()
            ->where('seller_profile_id', $seller->id)
            ->value('max_per_order') ?? '');
        $this->fillDeclaration($variant->product, startFromLast: true);
        $this->showQuickSellModal = true;
    }

    public function getQuickSellRequiresBisProperty(): bool
    {
        return (bool) ProductVariant::with('product.vertical')->find($this->selectedVariantId)?->product?->vertical?->requires_bis;
    }

    public function getQuickSellRequiresFssaiProperty(): bool
    {
        return (bool) ProductVariant::find($this->selectedVariantId)?->product?->vertical?->requires_fssai;
    }

    public function submitQuickSell(): void
    {
        $this->validate([
            'quick_sku' => ['required', 'string', 'max:100'],
            'quick_mrp' => ['required', 'numeric', 'min:1'],
            'quick_price' => ['required', 'numeric', 'min:1', 'lte:quick_mrp'],
            'quick_stock' => ['required', 'integer', 'min:0'],
            'quick_max_per_order' => ['nullable', 'integer', 'between:1,65535'],
        ]);

        /** @var SellerProfile $seller */
        $seller = Auth::user()->sellerProfile;
        $variant = ProductVariant::with('product')->findOrFail($this->selectedVariantId);

        $this->saveDeclaration($variant->product);

        $mrpPaise = (int) round(((float) $this->quick_mrp) * 100);
        $sellingPricePaise = (int) round(((float) $this->quick_price) * 100);

        // Uses createOrRestore to handle archived listings without duplicate key error
        Listing::createOrRestore([
            'seller_profile_id' => $seller->id,
            'product_variant_id' => $variant->id,
            'sku' => $this->quick_sku,
            'mrp' => $mrpPaise,
            'selling_price' => $sellingPricePaise,
            'stock' => (int) $this->quick_stock,
            'max_per_order' => $this->quick_max_per_order !== '' ? (int) $this->quick_max_per_order : null,
            'status' => ListingStatus::Active,
        ]);

        $this->showQuickSellModal = false;
        session()->flash('status', "Product [{$variant->product->title}] listed successfully. Your offer is now live!");
        $this->redirect(route('seller.dashboard'), navigate: true);
    }

    // --- Stepper Navigation & Autosave ---

    public function selectVertical(int $verticalId): void
    {
        $this->vertical_id = $verticalId;
        $this->brand_id ??= Brand::firstOrCreate(
            ['slug' => 'generic'],
            ['name' => 'Generic', 'status' => BrandStatus::Approved],
        )->id;

        // Most listings are one item named after their category; the seller can change both on the details step
        if (trim($this->generic_name) === '') {
            $this->generic_name = (string) Vertical::whereKey($verticalId)->value('name');
        }
        if (trim($this->net_quantity) === '' && $this->net_quantity_unit === NetQuantityUnit::Count->value) {
            $this->net_quantity = '1';
        }

        $this->autosaveDraft();
        $this->currentStep = 2;
    }

    public function selectBrand(int $brandId): void
    {
        $this->brand_id = $brandId;
        $this->autosaveDraft();
    }

    public function requestNewBrand(): void
    {
        $this->validate([
            'new_brand_name' => ['required', 'string', 'min:2', 'max:100', 'unique:brands,name'],
            'new_brand_logo' => ['nullable', 'image', 'max:2048'],
        ]);

        /** @var SellerProfile $seller */
        $seller = Auth::user()->sellerProfile;

        $logoPath = null;
        if ($this->new_brand_logo) {
            $logoPath = $this->new_brand_logo->store('brand-logos', 'public');
        }

        $brand = Brand::create([
            'name' => $this->new_brand_name,
            'logo_path' => $logoPath,
            'status' => BrandStatus::Pending,
            'requested_by' => $seller->id,
        ]);

        $this->brand_id = $brand->id;
        $this->showRequestBrandModal = false;
        $this->reset(['new_brand_name', 'new_brand_logo']);

        $this->autosaveDraft();
        session()->flash('brand_requested', "Brand [{$brand->name}] submitted for review and selected for this product.");
    }

    public function addHighlight(): void
    {
        if (count($this->highlights) < 8) {
            $this->highlights[] = '';
        }
    }

    public function removeHighlight(int $index): void
    {
        unset($this->highlights[$index]);
        $this->highlights = array_values($this->highlights);
        if (empty($this->highlights)) {
            $this->highlights = [''];
        }
    }

    /**
     * Photos come before the title and description: a product cannot move on without at least one.
     */
    public function savePhotos(): void
    {
        $this->autosaveDraft();

        if (! $this->draftHasPhotos()) {
            $this->addError('uploadedImages', 'Add at least one photo of the product to continue.');

            return;
        }

        $this->currentStep = 3;
    }

    protected function draftHasPhotos(): bool
    {
        return $this->draftProductId !== null
            && ProductImage::where('product_id', $this->draftProductId)->whereNull('product_variant_id')->exists();
    }

    /**
     * The draft's own photos, main photo first.
     *
     * @return Collection<int, ProductImage>
     */
    public function draftPhotos(): Collection
    {
        if (! $this->draftProductId) {
            return collect();
        }

        return ProductImage::where('product_id', $this->draftProductId)
            ->whereNull('product_variant_id')
            ->orderByDesc('is_primary')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public function removePhoto(int $imageId): void
    {
        $image = $this->draftProductId
            ? ProductImage::where('product_id', $this->draftProductId)->find($imageId)
            : null;
        if (! $image) {
            return;
        }

        $wasPrimary = $image->is_primary;
        $image->delete();

        // Keep one main photo while any are left
        if ($wasPrimary) {
            $this->draftPhotos()->first()?->update(['is_primary' => true]);
        }
    }

    public function makePrimaryPhoto(int $imageId): void
    {
        $image = $this->draftProductId
            ? ProductImage::where('product_id', $this->draftProductId)->whereNull('product_variant_id')->find($imageId)
            : null;
        if (! $image) {
            return;
        }

        ProductImage::where('product_id', $this->draftProductId)->whereKeyNot($image->id)->update(['is_primary' => false]);
        $image->update(['is_primary' => true]);
    }

    // --- AI help (config/ai.php; switched on per seller by an admin) ---

    public function getAiAvailableProperty(): bool
    {
        return app(AiAccess::class)->availableTo(Auth::user()->sellerProfile);
    }

    public function getAiRemainingProperty(): int
    {
        $seller = Auth::user()->sellerProfile;

        return $seller ? app(AiAccess::class)->remainingToday($seller) : 0;
    }

    /**
     * Fill the title, description and highlights from the product's photos, plus any blank specs AI can see. The
     * seller checks it all before continuing.
     */
    public function writeWithAi(): void
    {
        $this->resetErrorBag(['ai', 'aiNote']);

        // Already writing: one request at a time
        if ($this->aiJobToken !== null) {
            return;
        }

        $this->autosaveDraft();

        $draft = $this->draftProductId ? Product::find($this->draftProductId) : null;
        if (! $draft || ! $this->draftHasPhotos()) {
            $this->addError('ai', 'Add a photo of the product first.');

            return;
        }

        $note = \App\Ai\Support\SellerNote::clean($this->aiNote);
        if ($problem = \App\Ai\Support\SellerNote::problem($note)) {
            $this->addError('aiNote', $problem);

            return;
        }

        $seller = Auth::user()->sellerProfile;
        if ($reason = app(AiAccess::class)->refusal($seller, AiRequest::FEATURE_PRODUCT_COPY, $draft->id)) {
            $this->addError('ai', $reason);

            return;
        }

        $token = (string) Str::uuid();
        ProductCopyResult::start($token);
        $this->aiJobToken = $token;
        $this->aiJobStartedAt = now()->getTimestamp();

        // On the server the writing runs in the background and the page checks for it (checkAiCopy); without a
        // queue for it (a PC, tests) it runs at once, as it always did
        if (AiBackground::queued()) {
            AiBackground::dispatch(new WriteProductCopyJob($token, $seller->id, $draft->id, true, $note !== '' ? $note : null));
        } else {
            WriteProductCopyJob::dispatchSync($token, $seller->id, $draft->id, false, $note !== '' ? $note : null);
        }

        $this->checkAiCopy();
    }

    /**
     * How long the page keeps waiting before giving up on a background answer.
     */
    public function aiWaitSeconds(): int
    {
        return WriteProductCopyJob::pageWaitSeconds();
    }

    /**
     * Polled every few seconds while AI is writing: fills the form once the answer is in.
     */
    public function checkAiCopy(): void
    {
        if ($this->aiJobToken === null) {
            return;
        }

        $result = ProductCopyResult::get($this->aiJobToken);
        $status = $result['status'] ?? null;

        if ($status === null || $status === ProductCopyResult::PENDING) {
            if (now()->getTimestamp() - (int) $this->aiJobStartedAt > $this->aiWaitSeconds()) {
                $this->stopAiJob();
                $this->addError('ai', 'AI is taking too long right now. Please try again in a few minutes, or write it yourself.');
            }

            return;
        }

        $copy = $result['copy'] ?? null;
        $error = $result['error'] ?? null;
        $this->stopAiJob();

        if ($status === ProductCopyResult::FAILED || ! is_array($copy)) {
            $this->addError('ai', $error ?: 'AI could not write this product. Please try again, or write it yourself.');

            return;
        }

        $this->applyAiCopy($copy);
    }

    protected function stopAiJob(): void
    {
        if ($this->aiJobToken !== null) {
            ProductCopyResult::forget($this->aiJobToken);
        }

        $this->aiJobToken = null;
        $this->aiJobStartedAt = null;
    }

    /**
     * @param  array{title: string, description: string, highlights: list<string>, generic_name: string, specs: array<string, string>}  $copy
     */
    protected function applyAiCopy(array $copy): void
    {
        if ($copy['title'] === '' && $copy['description'] === '') {
            $this->addError('ai', 'AI could not describe this product from its photos. Please write it yourself.');

            return;
        }

        $this->title = $copy['title'] ?: $this->title;
        $this->description = $copy['description'] ?: $this->description;
        $this->highlights = $copy['highlights'] ?: $this->highlights;

        // The generic name starts as the category's name; AI's reading of the photo is usually closer
        $verticalName = (string) Vertical::whereKey($this->vertical_id)->value('name');
        if ($copy['generic_name'] !== '' && (trim($this->generic_name) === '' || $this->generic_name === $verticalName)) {
            $this->generic_name = $copy['generic_name'];
        }

        // Specs the seller already chose are never overwritten
        foreach ($copy['specs'] as $code => $value) {
            if (blank($this->specs[$code] ?? null)) {
                $this->specs[$code] = $value;
            }
        }

        session()->flash('ai_status', 'AI filled this in from your photos. Check every line before you continue, and add anything only you know (age range, safety marks, what is in the box).');
    }

    /**
     * Suggest up to three of the site's verticals from a photo and/or a few words. The photo is kept for the
     * photos step, so the seller does not upload it twice.
     */
    public function suggestCategory(CategorySuggester $suggester): void
    {
        $this->resetErrorBag(['ai', 'aiCategoryPhoto']);
        $this->aiSuggestedVerticalIds = [];

        if ($this->aiCategoryPhoto) {
            $this->validate(
                ['aiCategoryPhoto' => ProductImage::UPLOAD_RULES],
                collect(ProductImage::UPLOAD_MESSAGES)->mapWithKeys(fn ($message, $rule) => ["aiCategoryPhoto.{$rule}" => $message])->all(),
            );
        }

        try {
            $suggested = $suggester->suggest(
                Auth::user()->sellerProfile,
                $this->aiCategoryPhoto?->getRealPath() ?: null,
                $this->aiCategoryWords,
            );
        } catch (AiRequestFailed $e) {
            $this->addError('ai', $e->getMessage());

            return;
        }

        if ($suggested->isEmpty()) {
            $this->addError('ai', 'AI could not match this to a category. Please search for it instead.');

            return;
        }

        $this->aiSuggestedVerticalIds = $suggested->pluck('id')->all();

        if ($this->aiCategoryPhoto && empty($this->uploadedImages)) {
            $this->uploadedImages = [$this->aiCategoryPhoto];
        }
    }

    public function getAiSuggestedVerticalsProperty()
    {
        if ($this->aiSuggestedVerticalIds === []) {
            return collect();
        }

        $byId = Vertical::with('category')->whereIn('id', $this->aiSuggestedVerticalIds)->where('is_active', true)->get()->keyBy('id');

        return collect($this->aiSuggestedVerticalIds)->map(fn ($id) => $byId->get($id))->filter()->values();
    }

    public function saveDetails(): void
    {
        if (! $this->draftHasPhotos()) {
            $this->currentStep = 2;
            $this->addError('uploadedImages', 'Add at least one photo of the product before its details.');

            return;
        }

        $this->validate([
            'brand_id' => ['required', 'exists:brands,id'],
            'title' => ['required', 'string', 'min:5', 'max:255'],
            'description' => ['required', 'string', 'min:10', 'max:3000'],
            'generic_name' => ['required', 'string', 'min:2', 'max:120'],
            'food_mark' => ['nullable', Rule::enum(FoodMark::class)],
            'net_quantity' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'net_quantity_unit' => ['required', Rule::enum(NetQuantityUnit::class)],
        ]);
        $this->personalisationToSave();

        $this->highlights = array_values(array_filter($this->highlights, fn ($h) => trim($h) !== ''));
        if (empty($this->highlights)) {
            $this->highlights = [''];
        }

        $this->autosaveDraft();
        $this->currentStep = 4;
        $this->ensureSingleVariantRow();
    }

    /**
     * Opening the variants step for a category without variant options gives the seller one row to price.
     */
    public function updatedCurrentStep(mixed $value): void
    {
        if ((int) $value === 4) {
            $this->ensureSingleVariantRow();
        }
    }

    public function variantLabel(array $options): string
    {
        if ($options === []) {
            return 'Single item';
        }

        $attributes = $this->selectedVerticalModel?->attributes->keyBy('code');

        return collect($options)->map(function (string $value, string $code) use ($attributes): string {
            $options = $attributes?->get($code)?->options ?? [];

            return collect($options)->firstWhere('value', $value)['label'] ?? $value;
        })->implode(' / ');
    }

    public function verticalHasVariantOptions(): bool
    {
        return $this->vertical_id !== null
            && VerticalAttribute::where('vertical_id', $this->vertical_id)->where('is_variant', true)->exists();
    }

    /**
     * For a category with no variant options (e.g. Table Lamps) the product is one item: one row with no options,
     * keyed "default", for its SKU, MRP, price and stock.
     */
    protected function ensureSingleVariantRow(): void
    {
        if ($this->verticalHasVariantOptions() || ! empty($this->variantRows)) {
            return;
        }

        $existing = null;
        $listing = null;
        if ($this->draftProductId) {
            $existing = ProductVariant::where('product_id', $this->draftProductId)
                ->where('variant_key', self::SINGLE_VARIANT_KEY)
                ->with('listings')
                ->first();
            $listing = $existing?->listings->firstWhere('seller_profile_id', Auth::user()->sellerProfile->id);
        }

        $taken = $this->takenSkus();
        $this->variantRows = [[
            'id' => $existing?->id,
            'variant_id' => $existing?->id,
            'key' => self::SINGLE_VARIANT_KEY,
            'variant_attributes' => [],
            'sku' => $listing?->sku ?? $this->suggestSku($this->skuStem(Brand::whereKey($this->brand_id)->value('slug')), [], $taken),
            'mrp' => $listing ? (string) $listing->mrpInRupees() : '',
            'selling_price' => $listing ? (string) $listing->sellingPriceInRupees() : '',
            'stock' => $listing ? (string) $listing->stock : '',
            'barcode' => $existing?->barcode ?? $this->scannedBarcode ?? '',
            'weight' => (string) ($existing?->weight ?? ''),
            'net_quantity' => (string) ($existing?->net_quantity ?? ''),
            'net_quantity_unit' => $existing?->net_quantity_unit->value ?? '',
            'max_per_order' => (string) ($listing?->max_per_order ?? ''),
        ]];
    }

    public function isVariantOptionSelected(string $code, string $value): bool
    {
        $options = $this->selectedVariantOptions[$code] ?? null;

        return is_array($options) && in_array($value, $options, true);
    }

    public function toggleVariantOption(string $code, string $value): void
    {
        if (! isset($this->selectedVariantOptions[$code]) || ! is_array($this->selectedVariantOptions[$code])) {
            $this->selectedVariantOptions[$code] = [];
        }

        if (in_array($value, $this->selectedVariantOptions[$code], true)) {
            $this->selectedVariantOptions[$code] = array_values(array_diff($this->selectedVariantOptions[$code], [$value]));
        } else {
            // Guard: Cannot add hidden/retired options to a new variant unless already used on this product
            $draftProd = $this->draftProductId ? Product::with('variants')->find($this->draftProductId) : null;
            $varAttr = VerticalAttribute::where('vertical_id', $this->vertical_id)->where('code', $code)->first();
            if ($varAttr) {
                $opt = collect($varAttr->options ?? [])->firstWhere('value', $value);
                $isActive = ! empty($opt['is_active']) && empty($opt['is_retired']);

                $isExistingOnProduct = false;
                if ($draftProd) {
                    foreach ($draftProd->variants as $v) {
                        if (! $v->trashed() && isset($v->variant_attributes[$code]) && (string) $v->variant_attributes[$code] === (string) $value) {
                            $isExistingOnProduct = true;
                            break;
                        }
                    }
                }

                if (! $isActive && ! $isExistingOnProduct) {
                    $this->addError('variantRows', "Option '{$value}' is retired or inactive and cannot be added to a new variant.");

                    return;
                }
            }

            $this->selectedVariantOptions[$code][] = $value;
        }

        $this->generateVariantGrid();
    }

    public function removeVariantRow(int $index): void
    {
        unset($this->variantRows[$index]);
        $this->variantRows = array_values($this->variantRows);
    }

    public function generateVariantGrid(): void
    {
        $cleanSelected = [];
        foreach ($this->selectedVariantOptions as $code => $values) {
            if (is_array($values) && ! empty($values)) {
                $cleanSelected[$code] = array_values(array_filter($values, fn ($v) => is_string($v) && $v !== ''));
            }
        }

        if (empty($cleanSelected)) {
            $this->variantRows = [];

            return;
        }

        // Build Cartesian product
        $arrays = $cleanSelected;

        $combinations = [[]];
        foreach ($arrays as $key => $values) {
            $tmp = [];
            foreach ($combinations as $combination) {
                foreach ($values as $value) {
                    $tmp[] = array_merge($combination, [$key => $value]);
                }
            }
            $combinations = $tmp;
        }

        $newRows = [];
        $brand = Brand::find($this->brand_id);
        $skuStem = $this->skuStem($brand?->slug);
        $takenSkus = $this->takenSkus();

        foreach ($combinations as $combo) {
            $normKey = VariantKeyNormalizer::normalize($combo);

            // Check if this row already existed
            $existing = collect($this->variantRows)->firstWhere('key', $normKey);

            if ($existing) {
                $newRows[] = $existing;
            } else {
                // If draft already has this variant in DB, retain its id and existing offer values
                $existingDbVariant = null;
                $existingListing = null;
                if ($this->draftProductId) {
                    $existingDbVariant = ProductVariant::where('product_id', $this->draftProductId)
                        ->where('variant_key', $normKey)
                        ->with('listings')
                        ->first();
                    if ($existingDbVariant && Auth::user()?->sellerProfile) {
                        $existingListing = $existingDbVariant->listings->firstWhere('seller_profile_id', Auth::user()->sellerProfile->id);
                    }
                }

                $newRows[] = [
                    'id' => $existingDbVariant?->id,
                    'variant_id' => $existingDbVariant?->id,
                    'key' => $normKey,
                    'variant_attributes' => $combo,
                    'sku' => $existingListing?->sku ?? $this->suggestSku($skuStem, $combo, $takenSkus),
                    'mrp' => $existingListing ? (string) $existingListing->mrpInRupees() : ($this->batch_mrp ?: ''),
                    'selling_price' => $existingListing ? (string) $existingListing->sellingPriceInRupees() : ($this->batch_price ?: ''),
                    'stock' => $existingListing ? (string) $existingListing->stock : ($this->batch_stock ?: ''),
                    'barcode' => $existingDbVariant?->barcode ?? '',
                    'weight' => (string) ($existingDbVariant?->weight ?? ''),
                    'net_quantity' => (string) ($existingDbVariant?->net_quantity ?? ''),
                    'net_quantity_unit' => $existingDbVariant?->net_quantity_unit->value ?? '',
                    'max_per_order' => (string) ($existingListing?->max_per_order ?? ''),
                ];
            }
        }

        if ($this->scannedBarcode && $newRows !== [] && blank($newRows[0]['barcode'] ?? null)) {
            $newRows[0]['barcode'] = $this->scannedBarcode;
        }

        $this->variantRows = $newRows;
    }

    /**
     * The start of a suggested SKU: brand and the first words of the title, e.g. "LEGO-WOODEN-STACKING-TOY".
     */
    protected function skuStem(?string $brandSlug): string
    {
        $title = Str::limit(Str::slug($this->title ?: 'product'), 24, '');
        $brandPart = $brandSlug === 'generic' ? null : $brandSlug;

        return strtoupper(trim(collect([$brandPart, rtrim($title, '-')])->filter()->join('-'), '-'));
    }

    /**
     * SKUs a new suggestion must not repeat: the seller's other listings and the rows already on screen.
     *
     * @return array<string, true>
     */
    protected function takenSkus(): array
    {
        $taken = Listing::where('seller_profile_id', Auth::user()->sellerProfile->id)
            ->when($this->draftProductId, fn ($q) => $q->whereDoesntHave('variant', fn ($v) => $v->where('product_id', $this->draftProductId)))
            ->pluck('sku')
            ->merge(collect($this->variantRows)->pluck('sku'))
            ->filter()
            ->mapWithKeys(fn ($sku) => [strtoupper((string) $sku) => true])
            ->all();

        return $taken;
    }

    /**
     * A SKU for one variant, e.g. "LEGO-WOODEN-STACKING-TOY-RED-M", numbered when that is taken. The seller can
     * overwrite it.
     *
     * @param  array<string, string>  $combo
     * @param  array<string, true>  $taken  updated with the suggestion
     */
    protected function suggestSku(string $stem, array $combo, array &$taken): string
    {
        $values = collect($combo)->map(fn ($v) => Str::limit(Str::slug((string) $v), 12, ''))->filter()->join('-');
        $base = Str::limit(strtoupper(trim($stem.'-'.$values, '-')), 90, '');
        $sku = $base;

        for ($n = 2; isset($taken[$sku]); $n++) {
            $sku = "{$base}-{$n}";
        }

        $taken[$sku] = true;

        return $sku;
    }

    public function applyToAll(): void
    {
        if ($this->batch_mrp !== '') {
            foreach ($this->variantRows as &$row) {
                $row['mrp'] = $this->batch_mrp;
            }
        }
        if ($this->batch_price !== '') {
            foreach ($this->variantRows as &$row) {
                $row['selling_price'] = $this->batch_price;
            }
        }
        if ($this->batch_stock !== '') {
            foreach ($this->variantRows as &$row) {
                $row['stock'] = $this->batch_stock;
            }
        }
    }

    public function saveVariants(): void
    {
        $this->resetValidation();
        $this->ensureSingleVariantRow();
        $this->autosaveDraft();

        if (! $this->draftProductId) {
            $this->addError('variantRows', 'Please select a vertical and brand first.');

            return;
        }

        if (empty($this->variantRows)) {
            $this->addError('variantRows', 'Please select at least one variant combination.');

            return;
        }

        $draft = Product::find($this->draftProductId);
        /** @var SellerProfile $seller */
        $seller = Auth::user()->sellerProfile;

        $validator = new VariantOfferValidator();
        $validationResult = $validator->validateRows($this->variantRows, $seller->id, $draft, requireAtLeastOneActive: true);

        if (! empty($validationResult['errors'])) {
            foreach ($validationResult['errors'] as $key => $msg) {
                if ($key === 'general') {
                    $this->addError('variantRows', $msg);
                } else {
                    $this->addError("variantRows.{$key}", $msg);
                }
            }

            return;
        }

        // Sync valid rows to DB via transaction & lock
        $syncService = new VariantSyncService();
        $syncService->sync($draft, $seller, $validationResult['validRows']);

        // Update variantRows with fresh DB variant IDs
        $freshVariants = $draft->variants()->get();
        foreach ($this->variantRows as &$r) {
            $matched = $freshVariants->firstWhere('variant_key', $r['key'] ?? '');
            if ($matched) {
                $r['id'] = $matched->id;
                $r['variant_id'] = $matched->id;
            }
        }
        unset($r);

        $this->scannedBarcode = null;
        $this->currentStep = 5;
    }

    /**
     * Reject anything that is not a real photo as soon as it is uploaded, and clear the batch so it is never stored.
     */
    public function updatedUploadedImages(): void
    {
        try {
            $this->validateUploadedImages();
        } catch (ValidationException $e) {
            $this->uploadedImages = [];

            throw $e;
        }
    }

    protected function validateUploadedImages(): void
    {
        $this->validate(
            ['uploadedImages.*' => ProductImage::UPLOAD_RULES],
            collect(ProductImage::UPLOAD_MESSAGES)->mapWithKeys(fn ($message, $rule) => ["uploadedImages.*.{$rule}" => $message])->all(),
        );
    }

    /**
     * The draft this seller is building; saved first if needed, so a video can attach to it.
     */
    protected function videoProduct(): ?Product
    {
        if (! $this->draftProductId) {
            $this->autosaveDraft();
        }

        $sellerId = Auth::user()?->sellerProfile?->id;

        return $this->draftProductId && $sellerId
            ? Product::where('created_by', $sellerId)->find($this->draftProductId)
            : null;
    }

    public function autosaveDraft(): void
    {
        /** @var SellerProfile $seller */
        $seller = Auth::user()->sellerProfile;

        if (! $this->vertical_id || ! $this->brand_id) {
            return;
        }

        $productData = [
            'vertical_id' => $this->vertical_id,
            'brand_id' => $this->brand_id,
            'title' => $this->title ?: self::UNTITLED_DRAFT,
            'description' => $this->description ?: '',
            'highlights' => array_values(array_filter($this->highlights, fn ($h) => trim($h) !== '')),
            'specs' => $this->specs,
            'generic_name' => trim($this->generic_name) ?: null,
            'food_mark' => FoodMark::tryFrom($this->food_mark),
            'net_quantity' => is_numeric($this->net_quantity) && (float) $this->net_quantity > 0 ? $this->net_quantity : null,
            'net_quantity_unit' => NetQuantityUnit::tryFrom($this->net_quantity_unit),
            'created_by' => $seller->id,
            'qc_status' => ProductQcStatus::Draft,
        ];
        // Rows that break the rules are not saved yet; saveDetails() shows the seller why
        if (($personalisation = $this->personalisationToAutosave()) !== false) {
            $productData['personalisation'] = $personalisation;
        }

        if ($this->draftProductId) {
            $draft = Product::find($this->draftProductId);
            if ($draft) {
                $draft->update($productData);
            }
        } else {
            $draft = Product::create($productData);
            $this->draftProductId = $draft->id;
        }

        // Save uploaded images
        if (! empty($this->uploadedImages) && $this->draftProductId) {
            $this->validateUploadedImages();
            // Later batches go after the photos already saved; the first photo ever is the main one
            $existing = ProductImage::where('product_id', $this->draftProductId)->whereNull('product_variant_id');
            $hasAny = (clone $existing)->exists();
            $nextSort = $hasAny ? ((int) (clone $existing)->max('sort_order')) + 1 : 0;
            $hasPrimary = (clone $existing)->where('is_primary', true)->exists();
            foreach (array_values($this->uploadedImages) as $idx => $img) {
                $path = $img->store('product-images', 'public');
                ProductImage::create([
                    'product_id' => $this->draftProductId,
                    'path' => $path,
                    'sort_order' => $nextSort + $idx,
                    'is_primary' => ! $hasPrimary && $idx === 0,
                    'status' => ProductImageStatus::Live,
                ]);
            }
            $this->uploadedImages = [];
        }
    }

    /**
     * "Save as Draft": keep everything so far and leave the wizard; the draft waits in My Products to be continued.
     */
    public function saveDraftAndClose(): void
    {
        $this->autosaveDraft();

        if (! $this->draftProductId) {
            session()->flash('qc_error', 'Choose the category and brand first, so there is something to save.');

            return;
        }

        if ($this->currentStep === 5 && ($this->declaration['confirmed'] ?? false)) {
            $this->saveDeclaration(Product::findOrFail($this->draftProductId));
        }

        $title = Product::whereKey($this->draftProductId)->value('title') ?: 'Your product';
        session()->flash('status', "Draft \"{$title}\" saved. Continue it any time from Drafts in My Products.");
        $this->redirectRoute('seller.products.index', navigate: true);
    }

    public function submitToQc(): void
    {
        $this->resetValidation();
        $this->autosaveDraft();

        $draft = Product::with(['variants.listings', 'images', 'vertical.attributes'])->findOrFail($this->draftProductId);

        // Check for variant issues or needs_update
        $issues = $draft->variantIssues();
        if (! empty($issues) || $draft->needs_update) {
            $issueSummary = ! empty($issues) ? collect($issues)->pluck('message')->join('; ') : 'Product requires variant updates before QC submission.';
            session()->flash('qc_error', "Cannot submit for QC: {$issueSummary}");
            $this->currentStep = 4;

            return;
        }

        // Validate complete product ready for QC
        if ($draft->title === self::UNTITLED_DRAFT || mb_strlen($draft->title) < 5 || mb_strlen($draft->description) < 10) {
            session()->flash('qc_error', 'Title and description must be completed before submitting.');
            $this->currentStep = 3;

            return;
        }

        if ($missing = $draft->missingDeclarations()) {
            session()->flash('qc_error', 'Add the product\'s '.implode(' and ', $missing).' before submitting.');
            $this->currentStep = 3;

            return;
        }

        if (($this->madeToOrder && $this->personalisationToAutosave() === false) || ! app(PersonalisationRules::class)->passes($draft->personalisation)) {
            session()->flash('qc_error', 'Fix the made-to-order details before submitting: customers can only be asked for what goes on the product.');
            $this->currentStep = 3;

            return;
        }

        if ($draft->variants->isEmpty()) {
            session()->flash('qc_error', 'At least one variant must be created.');
            $this->currentStep = 4;

            return;
        }

        if ($draft->images->isEmpty()) {
            session()->flash('qc_error', 'At least one product image must be uploaded before submitting to QC.');
            $this->currentStep = 2;

            return;
        }

        $this->currentStep = 5;
        if (($this->declaration['confirmed'] ?? false) || ! app(DeclarationService::class)->isComplete(Auth::user()->sellerProfile, $draft)) {
            $this->saveDeclaration($draft);
        }

        // Transition product and variants to QC Pending
        $draft->submitForQc();
        foreach ($draft->variants as $variant) {
            $variant->submitForQc();
        }

        session()->flash('status', "Product [{$draft->title}] submitted for QC review. You will be notified once approved.");
        $this->redirect(route('seller.dashboard'), navigate: true);
    }

    public function getSelectedVerticalModelProperty(): ?Vertical
    {
        return $this->vertical_id ? Vertical::with(['category', 'attributes'])->find($this->vertical_id) : null;
    }

    public function getSelectedBrandModelProperty(): ?Brand
    {
        return $this->brand_id ? Brand::find($this->brand_id) : null;
    }

    public function getAvailableVerticalsProperty()
    {
        return Vertical::with('category')
            ->where('is_active', true)
            ->when($this->vertical_search !== '', function ($q) {
                $q->where('name', 'like', "%{$this->vertical_search}%")
                    ->orWhereHas('category', fn ($c) => $c->where('name', 'like', "%{$this->vertical_search}%"));
            })
            ->orderBy('name')
            ->get();
    }

    public function getAvailableBrandsProperty()
    {
        return Brand::where('status', BrandStatus::Approved)
            ->orWhere(fn ($q) => $q->where('requested_by', Auth::user()->sellerProfile?->id))
            ->when($this->brand_search !== '', fn ($q) => $q->where('name', 'like', "%{$this->brand_search}%"))
            ->orderBy('name')
            ->get();
    }

    public function getFeePreview(float|int|string $price, ?int $verticalId = null, ?float $weightKg = null): ?\App\Fees\DTOs\FeeBreakdownDto
    {
        $priceFloat = (float) $price;
        if ($priceFloat <= 0) {
            return null;
        }

        $calculator = app(\App\Fees\Contracts\FeeCalculatorInterface::class);
        $profile = Auth::user()?->sellerProfile;

        $weightGrams = $weightKg !== null ? (int) round($weightKg * 1000) : null;

        $input = new \App\Fees\DTOs\FeeQuoteInput(
            pricePaise: (int) round($priceFloat * 100),
            productGstRate: (float) (Vertical::whereKey($verticalId ?? $this->vertical_id)->value('gst_rate') ?? 12.0),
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

{{-- kh-busy-buttons: every button shows a spinner while its action runs (resources/css/app.css) --}}
<div x-data="barcodeScanner((code) => $wire.lookupBarcode(code))" class="space-y-6 kh-busy-buttons">
    <!-- Header -->
    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h2 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Add New Product</h2>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">
                Search existing catalog to sell in seconds, or create a brand-new catalog product with variants.
            </p>
        </div>

        @if ($isCreatingNew)
            <button wire:click="$set('isCreatingNew', false)" type="button"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300 transition">
                ← Back to Catalog Search
            </button>
        @endif
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-900/50 dark:bg-green-950/30 dark:text-green-300">
            {{ session('status') }}
        </div>
    @endif

    @if (session('qc_error'))
        <div class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900/50 dark:bg-red-950/30 dark:text-red-300">
            {{ session('qc_error') }}
        </div>
    @endif

    <!-- SECTION A: ONE UNIFIED CATALOG SEARCH BOX -->
    @if (! $isCreatingNew)
        <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-6">
            <div>
                <label for="catalog-search" class="block text-base font-bold text-zinc-900 dark:text-white">
                    Step 1: Check if this product already exists in the Catalog
                </label>
                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                    Entering a UPID (e.g. <span class="font-mono">KHP...</span>), barcode, or title allows you to list immediately with zero wait time and no QC required.
                </p>

                <div class="mt-4 grid gap-3 sm:grid-cols-[auto_1fr]">
                    <button type="button" @click="scannerOpen = true; $nextTick(() => start())"
                            class="inline-flex min-h-12 items-center justify-center gap-2 rounded-lg bg-violet-700 px-5 text-sm font-semibold text-white hover:bg-violet-800">
                        <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 7V5a2 2 0 0 1 2-2h2m10 0h2a2 2 0 0 1 2 2v2M3 17v2a2 2 0 0 0 2 2h2m10 0h2a2 2 0 0 0 2-2v-2M7 8v8m3-8v8m4-8v8m3-8v8"/>
                        </svg>
                        Scan barcode
                    </button>
                    <form wire:submit="lookupBarcode" class="flex gap-2">
                        <label class="sr-only" for="barcode-lookup">Enter a product barcode</label>
                        <input wire:model="barcodeInput" id="barcode-lookup" type="text" inputmode="numeric"
                               autocomplete="off" placeholder="Or enter barcode"
                               class="min-h-12 min-w-0 flex-1 rounded-lg border border-zinc-300 bg-white px-3 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        <button type="submit" class="min-h-12 rounded-lg border border-zinc-300 px-4 text-sm font-semibold dark:border-zinc-700">Find</button>
                    </form>
                    @error('barcodeInput') <p class="text-xs text-red-600 sm:col-span-2">{{ $message }}</p> @enderror
                </div>

                <div class="relative mt-3">
                    <input wire:model.live.debounce.300ms="catalog_search" type="text" id="catalog-search"
                           placeholder="Search catalog by UPID, barcode, or product name..."
                           class="block w-full rounded-lg border border-zinc-300 bg-white py-3 pl-10 pr-4 text-sm text-zinc-900 placeholder:text-zinc-400 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                    <svg class="pointer-events-none absolute left-3.5 top-3.5 size-4 text-zinc-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                    </svg>
                </div>
            </div>

            <!-- Search Results Display -->
            @if ($this->searchResults->isNotEmpty())
                <div class="space-y-3 pt-2">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-zinc-500">Catalog Matches Found</h4>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        @foreach ($this->searchResults as $match)
                            <div wire:key="match-{{ $match->id }}" class="flex items-center justify-between rounded-xl border border-zinc-200 p-4 hover:border-zinc-300 dark:border-zinc-800 dark:hover:border-zinc-700 transition">
                                <div class="flex items-center gap-3">
                                    @php $img = $match->images->first() ?? $match->product->images->first(); @endphp
                                    @if ($img && $img->url())
                                        <img src="{{ $img->url() }}" alt="Product" class="size-12 rounded-lg object-cover border border-zinc-200 dark:border-zinc-700" />
                                    @else
                                        <div class="flex size-12 items-center justify-center rounded-lg bg-zinc-100 dark:bg-zinc-800 text-xs text-zinc-400 font-bold">
                                            KHP
                                        </div>
                                    @endif
                                    <div>
                                        <h5 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ $match->product->title }}</h5>
                                        <div class="text-xs text-zinc-500">
                                            Brand: <strong>{{ $match->product->brand?->name }}</strong> ·
                                            <span class="font-mono text-zinc-400">{{ $match->upid }}</span>
                                        </div>
                                        <div class="mt-1 flex flex-wrap gap-1">
                                            @foreach ($match->variant_attributes as $k => $v)
                                                <span class="inline-flex rounded-sm bg-zinc-100 px-1.5 py-0.2 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                                                    {{ $k }}: {{ $v }}
                                                </span>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>

                                <button wire:click="openQuickSellModal({{ $match->id }})" type="button" data-test="sell-this-product-btn"
                                        class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700 transition shadow-xs">
                                    Sell This
                                </button>
                            </div>
                        @endforeach
                    </div>
                </div>
            @elseif (strlen(trim($catalog_search)) >= 2)
                <div class="rounded-xl border border-dashed border-zinc-200 p-6 text-center dark:border-zinc-800">
                    <p class="text-xs text-zinc-500">No approved catalog products match "{{ $catalog_search }}".</p>
                    <button wire:click="startNewProduct" type="button" data-test="create-new-product-btn"
                            class="mt-3 inline-flex items-center gap-2 rounded-lg bg-zinc-900 px-4 py-2 text-xs font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100 transition shadow-xs">
                        + Create New Catalog Product
                    </button>
                </div>
            @endif

            <!-- Not found CTA -->
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-100 pt-6 dark:border-zinc-800">
                <span class="text-xs text-zinc-500">Product is not yet in the catalog?</span>
                <div class="flex flex-wrap items-center gap-2">
                    <button wire:click="$toggle('showQuickCreate')" type="button"
                            class="rounded-lg bg-violet-700 px-4 py-2 text-xs font-semibold text-white hover:bg-violet-800 transition">
                        ⚡ Quick Add (1-Screen)
                    </button>
                    <button wire:click="startNewProduct" type="button" data-test="start-new-stepper-btn"
                            class="rounded-lg border border-zinc-300 bg-white px-4 py-2 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:bg-zinc-700 transition">
                        Create New Product From Scratch →
                    </button>
                </div>
            </div>

            @if ($showQuickCreate)
                <form wire:submit="quickCreateProduct" class="space-y-4 rounded-xl border border-violet-200 bg-violet-50/40 p-5 dark:border-violet-900/50 dark:bg-violet-950/20">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-bold text-zinc-900 dark:text-white">Quick Add Product (1-Screen)</h3>
                        <button type="button" wire:click="$set('showQuickCreate', false)" class="text-xs text-zinc-500 hover:text-zinc-800">Close</button>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs font-medium">Product Name *</label>
                            <input wire:model="qc_title" type="text" placeholder="e.g. Amul Gold Milk" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800" />
                            @error('qc_title') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium">Product Type *</label>
                            <select wire:model="qc_vertical_id" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                                <option value="">Select product type...</option>
                                @foreach ($this->quickVerticals as $v)
                                    <option value="{{ $v->id }}">{{ $v->name }}</option>
                                @endforeach
                            </select>
                            @error('qc_vertical_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium">Pack Quantity &amp; Unit *</label>
                            <div class="flex gap-2">
                                <input wire:model="qc_qty" type="number" step="0.01" class="w-28 rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800" />
                                <select wire:model="qc_unit" class="flex-1 rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                                    <option value="g">g</option>
                                    <option value="kg">kg</option>
                                    <option value="ml">ml</option>
                                    <option value="l">L</option>
                                    <option value="count">pcs</option>
                                    <option value="pack">pack</option>
                                </select>
                            </div>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium">Food Mark</label>
                            <select wire:model="qc_food_mark" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                                <option value="veg">Veg</option>
                                <option value="non_veg">Non-Veg</option>
                                <option value="egg">Contains Egg</option>
                                <option value="">Not Food</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium">Selling Price (₹) *</label>
                            <input wire:model="qc_price" type="number" step="0.01" placeholder="e.g. 55" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800" />
                            @error('qc_price') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium">MRP (₹ optional)</label>
                            <input wire:model="qc_mrp" type="number" step="0.01" placeholder="Same as selling price" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800" />
                            @error('qc_mrp') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium">Opening Stock *</label>
                            <input wire:model="qc_stock" type="number" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium">Brand / Barcode (optional)</label>
                            <div class="flex gap-2">
                                <input wire:model="qc_brand" type="text" placeholder="Brand" class="w-1/2 rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800" />
                                <input wire:model="qc_barcode" type="text" inputmode="numeric" placeholder="Barcode" class="w-1/2 rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800" />
                            </div>
                        </div>
                    </div>
                    <div class="flex justify-end">
                        <button type="submit" class="rounded-lg bg-violet-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-violet-800">
                            Publish Product
                        </button>
                    </div>
                </form>
            @endif
        </div>

        <div x-cloak x-show="scannerOpen" x-on:keydown.escape.window="close()"
             class="fixed inset-0 z-50 flex items-center justify-center bg-zinc-950/70 p-4" role="dialog" aria-modal="true" aria-labelledby="barcode-scanner-title">
            <div class="w-full max-w-lg rounded-2xl bg-white p-5 shadow-2xl dark:bg-zinc-900">
                <div class="mb-4 flex items-center justify-between">
                    <h3 id="barcode-scanner-title" class="text-lg font-bold">Scan product barcode</h3>
                    <button type="button" @click="close()" aria-label="Close scanner" class="rounded-lg p-2 text-zinc-500 hover:bg-zinc-100 dark:hover:bg-zinc-800">
                        <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m6 6 12 12M18 6 6 18"/>
                        </svg>
                    </button>
                </div>
                <video x-ref="video" x-show="scanning" playsinline muted class="aspect-video w-full rounded-xl bg-zinc-950 object-cover"></video>
                <p x-show="starting" role="status" class="mt-3 text-sm text-zinc-600 dark:text-zinc-300">Starting the camera. Allow camera access if prompted.</p>
                <p x-show="scanning" class="mt-3 text-sm text-zinc-600 dark:text-zinc-300">Hold the barcode steady inside the camera view.</p>
                <p x-show="error" x-text="error" role="status" class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950/30 dark:text-amber-200"></p>
                <form wire:submit="lookupBarcode" @submit="close()" class="mt-4 flex gap-2">
                    <label class="sr-only" for="barcode-lookup-modal">Enter product barcode</label>
                    <input wire:model="barcodeInput" id="barcode-lookup-modal" type="text" inputmode="numeric"
                           autocomplete="off" placeholder="Enter barcode manually"
                           class="min-h-12 min-w-0 flex-1 rounded-lg border border-zinc-300 px-3 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                    <button type="submit" class="min-h-12 rounded-lg bg-violet-700 px-4 text-sm font-semibold text-white">Find</button>
                </form>
                @error('barcodeInput') <p class="mt-2 text-sm text-red-600">{{ $message }}</p> @enderror
                <label class="mt-3 flex min-h-12 w-full cursor-pointer items-center justify-center gap-2 rounded-lg border border-violet-300 bg-violet-50 px-4 text-sm font-semibold text-violet-800 hover:bg-violet-100 dark:border-violet-800 dark:bg-violet-950/40 dark:text-violet-200">
                    <span>Take photo of barcode</span>
                    <input type="file" accept="image/*" capture="environment" @change="scanPhoto($event)" class="sr-only" />
                </label>
                <button x-show="!scanning && error" type="button" @click="start()"
                        class="mt-3 min-h-12 w-full rounded-lg border border-zinc-300 font-semibold dark:border-zinc-700">Try camera again</button>
            </div>
        </div>
    @endif

    <!-- SECTION B: 5-STEP RESUMABLE CREATION WIZARD -->
    @if ($isCreatingNew)
        <div class="space-y-6">
            <!-- Stepper Progress Bar -->
            <div class="rounded-xl border border-zinc-200 bg-white p-4 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
                <nav class="flex items-center justify-between gap-1 overflow-x-auto text-xs font-medium">
                    @foreach ([1 => 'Vertical', 2 => 'Photos', 3 => 'Details', 4 => 'Sizes & Price', 5 => 'Review & Submit'] as $stepNo => $stepLabel)
                        @if ($stepNo > 1)
                            <span class="text-zinc-300 dark:text-zinc-700">──</span>
                        @endif
                        <button wire:click="$set('currentStep', {{ $stepNo }})" type="button"
                                class="flex shrink-0 items-center gap-2 {{ $currentStep >= $stepNo ? 'text-zinc-900 dark:text-white font-bold' : 'text-zinc-400' }}">
                            <span class="flex size-6 items-center justify-center rounded-full {{ $currentStep >= $stepNo ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-400' }}">{{ $stepNo }}</span>
                            <span class="hidden sm:inline">{{ $stepLabel }}</span>
                        </button>
                    @endforeach
                </nav>
                @php
                    $stepNames = [1 => 'Choose the type', 2 => 'Photos', 3 => 'Details', 4 => 'Sizes & price', 5 => 'Review & submit'];
                @endphp
                <p class="mt-3 text-sm font-bold text-zinc-900 sm:hidden dark:text-white" data-test="step-name">Step {{ $currentStep }} of 5 · {{ $stepNames[$currentStep] ?? '' }}</p>
            </div>

            <!-- STEP 1: VERTICAL PICKER -->
            @if ($currentStep === 1)
                <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-4">
                    <div>
                        <h3 class="text-lg font-bold text-zinc-900 dark:text-white">Step 1: Select Product Vertical</h3>
                        <p class="text-xs text-zinc-500">Choose the specific product category to load the correct tax rates and spec attributes.</p>
                    </div>

                    @if ($this->aiAvailable)
                        <div class="rounded-lg border border-violet-200 bg-violet-50/60 p-4 dark:border-violet-900/50 dark:bg-violet-950/20" data-test="ai-category-panel">
                            @if (! $showAiCategory)
                                <button type="button" wire:click="$set('showAiCategory', true)" data-test="ai-category-open" class="text-xs font-semibold text-violet-700 hover:underline dark:text-violet-300">
                                    Not sure which category? Let AI suggest →
                                </button>
                            @else
                                <div class="space-y-3">
                                    <p class="text-xs text-zinc-600 dark:text-zinc-300">Add a photo of the product, a few words about it, or both. AI suggests categories from our list; you choose.</p>
                                    <div class="grid gap-3 sm:grid-cols-2">
                                        <div>
                                            <input wire:model="aiCategoryPhoto" type="file" accept="image/jpeg,image/png,image/webp" aria-label="Product photo"
                                                   class="block w-full text-xs text-zinc-500 file:mr-3 file:rounded-md file:border-0 file:bg-white file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-zinc-700 dark:file:bg-zinc-800 dark:file:text-zinc-300" />
                                            <div wire:loading wire:target="aiCategoryPhoto" class="mt-1 text-xs text-zinc-500">Uploading photo...</div>
                                            @error('aiCategoryPhoto') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                                        </div>
                                        <input wire:model="aiCategoryWords" type="text" maxlength="300" placeholder="e.g. wooden stacking rings for babies" aria-label="Describe the product"
                                               class="block w-full rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                    </div>
                                    <div class="flex items-center gap-3">
                                        <button type="button" data-own-loading wire:click="suggestCategory" wire:loading.attr="disabled" wire:target="suggestCategory,aiCategoryPhoto" data-test="ai-category-btn"
                                                class="rounded-lg bg-violet-700 px-4 py-1.5 text-xs font-semibold text-white hover:bg-violet-800 disabled:opacity-50">
                                            <span wire:loading.remove wire:target="suggestCategory">Suggest categories</span>
                                            <span wire:loading wire:target="suggestCategory">Looking...</span>
                                        </button>
                                        <span class="text-[11px] text-zinc-500">{{ $this->aiRemaining }} AI uses left today</span>
                                    </div>
                                    @error('ai') <p class="text-xs text-red-600 dark:text-red-400" data-test="ai-error">{{ $message }}</p> @enderror

                                    @if ($this->aiSuggestedVerticals->isNotEmpty())
                                        <div class="space-y-2" data-test="ai-category-suggestions">
                                            <p class="text-xs font-semibold text-zinc-700 dark:text-zinc-300">Suggestions, best match first. Tap one to use it:</p>
                                            @foreach ($this->aiSuggestedVerticals as $i => $sv)
                                                <button type="button" wire:click="selectVertical({{ $sv->id }})" wire:key="ai-v-{{ $sv->id }}"
                                                        class="flex w-full flex-col rounded-lg border border-violet-200 bg-white p-3 text-left hover:border-violet-400 dark:border-violet-900 dark:bg-zinc-900">
                                                    <span class="text-sm font-semibold text-zinc-900 dark:text-white">{{ $sv->name }} @if ($i === 0)<span class="ml-1 text-[10px] font-bold uppercase text-violet-700 dark:text-violet-300">Best match</span>@endif</span>
                                                    <span class="text-xs text-zinc-500 dark:text-zinc-400">{{ $sv->breadcrumbString() }}</span>
                                                </button>
                                            @endforeach
                                            <p class="text-[11px] text-zinc-500">None right? Search the full list below.</p>
                                        </div>
                                    @endif
                                </div>
                            @endif
                        </div>
                    @endif

                    <div class="relative max-w-sm">
                        <input wire:model.live.debounce.200ms="vertical_search" type="text" placeholder="Search verticals (e.g. T-Shirt, Mobile)..."
                               class="block w-full rounded-lg border border-zinc-300 bg-white py-2 pl-9 pr-3 text-xs text-zinc-900 placeholder:text-zinc-400 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        <svg class="pointer-events-none absolute left-3 top-2.5 size-3.5 text-zinc-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                        </svg>
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 pt-2">
                        @forelse ($this->availableVerticals as $v)
                            <button wire:click="selectVertical({{ $v->id }})" type="button"
                                    class="flex flex-col text-left rounded-xl border p-4 transition {{ $vertical_id === $v->id ? 'border-zinc-900 bg-zinc-50 ring-2 ring-zinc-900 dark:border-white dark:bg-zinc-800/80 dark:ring-white' : 'border-zinc-200 bg-white hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:hover:border-zinc-700' }}">
                                <span class="font-semibold text-sm text-zinc-900 dark:text-white">{{ $v->name }}</span>
                                <span class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $v->breadcrumbString() }}</span>
                                <span class="mt-2 text-[11px] font-mono text-zinc-400">HSN: {{ $v->hsn_code }} (GST: {{ $v->gst_rate }}%)</span>
                            </button>
                        @empty
                            <div class="col-span-full py-8 text-center text-xs text-zinc-400">
                                No verticals found matching your search.
                            </div>
                        @endforelse
                    </div>
                </div>
            @endif

            <!-- STEP 2: PHOTOS (required before details) -->
            @if ($currentStep === 2)
                <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-5" data-test="photos-step">
                    <div>
                        <h3 class="text-lg font-bold text-zinc-900 dark:text-white">Step 2: Product Photos</h3>
                        <p class="text-xs text-zinc-500">
                            Add clear photos of the product before writing about it. At least one is needed. The main photo is the one customers see first.
                        </p>
                    </div>

                    @php $photos = $this->draftPhotos(); @endphp
                    @if ($photos->isNotEmpty())
                        <div class="flex flex-wrap gap-3">
                            @foreach ($photos as $photo)
                                <div wire:key="photo-{{ $photo->id }}" class="w-24 space-y-1" data-test="draft-photo">
                                    <div class="relative size-24 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                                        <img src="{{ $photo->url() }}" alt="Product photo" class="size-full object-cover" />
                                        @if ($photo->is_primary)
                                            <span class="absolute inset-x-0 bottom-0 bg-emerald-600 py-0.5 text-center text-[9px] font-bold text-white">Main photo</span>
                                        @endif
                                    </div>
                                    <div class="flex items-center justify-between text-[10px] font-semibold">
                                        @unless ($photo->is_primary)
                                            <button type="button" wire:click="makePrimaryPhoto({{ $photo->id }})" class="text-zinc-600 hover:underline dark:text-zinc-300">Make main</button>
                                        @else
                                            <span></span>
                                        @endunless
                                        <button type="button" wire:click="removePhoto({{ $photo->id }})" wire:confirm="Remove this photo?" class="text-red-600 hover:underline dark:text-red-400">Remove</button>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    <div>
                        <label for="prod-photos" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                            {{ $photos->isEmpty() ? 'Upload photos *' : 'Add more photos' }}
                        </label>
                        <p class="text-xs text-zinc-400">JPG, PNG or WEBP, at least 500×500, up to 10 MB each. Show the product from a few angles.</p>
                        <div class="mt-2 grid grid-cols-2 gap-2 sm:hidden" data-test="photo-buttons">
                            <label class="flex cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-zinc-300 px-3 py-4 text-sm font-bold text-zinc-800 dark:border-zinc-600 dark:text-zinc-200">
                                <flux:icon.camera class="size-7" /> Take a photo
                                <input wire:model="uploadedImages" type="file" multiple accept="image/jpeg,image/png,image/webp" capture="environment" class="sr-only" data-test="photos-camera" />
                            </label>
                            <label for="prod-photos" class="flex cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-zinc-300 px-3 py-4 text-sm font-bold text-zinc-800 dark:border-zinc-600 dark:text-zinc-200">
                                <flux:icon.photo class="size-7" /> Choose from phone
                            </label>
                        </div>
                        <input wire:model="uploadedImages" id="prod-photos" type="file" multiple accept="image/jpeg,image/png,image/webp"
                               class="mt-2 block w-full text-xs text-zinc-500 max-sm:sr-only file:mr-4 file:rounded-lg file:border-0 file:bg-zinc-100 file:px-4 file:py-2 file:text-xs file:font-semibold file:text-zinc-700 hover:file:bg-zinc-200 dark:file:bg-zinc-800 dark:file:text-zinc-300" />
                        <div wire:loading wire:target="uploadedImages" class="mt-1 text-xs text-zinc-500">Uploading photos...</div>
                        @foreach (collect($errors->get('uploadedImages.*'))->flatten()->unique() as $message)
                            <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                        @endforeach
                        @error('uploadedImages') <p class="mt-1 text-xs text-red-600 dark:text-red-400" data-test="photos-error">{{ $message }}</p> @enderror
                    </div>

                    <div class="border-t border-zinc-100 pt-4 dark:border-zinc-800">
                        <x-seller.product-video-field :video="$this->productVideo" :live="$this->liveProductVideo" />
                    </div>

                    <div class="max-md:sticky max-md:z-20 max-md:bottom-[calc(4.5rem+env(safe-area-inset-bottom))] max-md:-mx-6 max-md:bg-white/95 max-md:px-6 max-md:pb-3 max-md:backdrop-blur max-md:dark:bg-zinc-900/95 flex items-center justify-between gap-2 border-t border-zinc-100 pt-4 dark:border-zinc-800" data-test="step-actions">
                        <button type="button" wire:click="$set('currentStep', 1)" class="rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800 transition max-md:py-3 max-md:text-sm">
                            ← Back to Product Type
                        </button>
                        <button type="button" wire:click="savePhotos" wire:loading.attr="disabled" wire:target="uploadedImages,savePhotos" data-test="photos-next-btn" class="rounded-lg bg-zinc-900 px-5 py-2 text-xs font-semibold text-white max-md:py-3 max-md:text-sm hover:bg-zinc-800 disabled:opacity-50 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100 transition shadow-xs">
                            {{ count($uploadedImages) > 0 ? 'Save photos and continue →' : 'Continue to Details →' }}
                        </button>
                    </div>
                </div>
            @endif

            <!-- STEP 3: DETAILS & DYNAMIC SPECS -->
            @if ($currentStep === 3)
                <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-6">
                    <div>
                        <h3 class="text-lg font-bold text-zinc-900 dark:text-white">Step 3: Product Details & Specifications</h3>
                        <p class="text-xs text-zinc-500">
                            Enter the family details for <strong>{{ $this->selectedVerticalModel?->name }}</strong> under brand <strong>{{ $this->selectedBrandModel?->name }}</strong>.
                        </p>
                    </div>

                    @if (session('ai_status'))
                        <div class="rounded-lg border border-violet-200 bg-violet-50 p-3 text-xs text-violet-900 dark:border-violet-900/50 dark:bg-violet-950/30 dark:text-violet-200" data-test="ai-status">
                            {{ session('ai_status') }}
                        </div>
                    @endif

                    @if ($this->aiAvailable)
                        <div class="flex flex-wrap items-center gap-3 rounded-lg border border-violet-200 bg-violet-50/60 p-3 dark:border-violet-900/50 dark:bg-violet-950/20">
                            @if ($aiJobToken)
                                {{-- Writing in the background: the bar creeps towards 95% over about a minute; the form fills in when the answer arrives --}}
                                <div class="w-full space-y-1.5" wire:poll.2s="checkAiCopy" data-test="ai-progress"
                                     x-data="{ started: {{ (int) $aiJobStartedAt }}, now: Math.floor(Date.now() / 1000), timer: null }"
                                     x-init="timer = setInterval(() => now = Math.floor(Date.now() / 1000), 500)"
                                     x-on:remove="clearInterval(timer)">
                                    <div class="flex items-center justify-between text-xs font-semibold text-violet-900 dark:text-violet-200">
                                        <span>AI is writing from your photos…</span>
                                        <span x-text="Math.max(0, now - started) + 's'"></span>
                                    </div>
                                    <div class="h-2 w-full overflow-hidden rounded-full bg-violet-100 dark:bg-violet-950">
                                        <div class="h-full rounded-full bg-violet-600 transition-all duration-500"
                                             x-bind:style="'width: ' + Math.min(95, Math.round(100 * (1 - Math.exp(-Math.max(0, now - started) / 25)))) + '%'"></div>
                                    </div>
                                    <p class="text-[11px] text-zinc-600 dark:text-zinc-400">This usually takes 10 to 60 seconds. Keep this page open; the form fills in by itself.</p>
                                </div>
                            @else
                                {{-- Optional note to AI about the photos: checked for links, contact details and attempts to give AI orders --}}
                                <div class="w-full" x-data="{ n: @entangle('aiNote') }">
                                    <label for="ai-note" class="block text-[11px] font-medium text-zinc-700 dark:text-zinc-300">Tell AI about your photos (optional)</label>
                                    <textarea id="ai-note" x-model="n" rows="2" maxlength="{{ \App\Ai\Support\SellerNote::MAX_LENGTH }}" data-test="ai-note"
                                              placeholder="e.g. Wooden base, warm white light, about 15 cm tall. The second photo shows it switched on."
                                              class="mt-1 block w-full rounded-lg border border-violet-200 bg-white px-3 py-2 text-xs text-zinc-900 focus:border-violet-500 focus:outline-hidden focus:ring-1 focus:ring-violet-500 dark:border-violet-900/60 dark:bg-zinc-900 dark:text-white"></textarea>
                                    <p class="mt-0.5 text-[10px] text-zinc-500 dark:text-zinc-400">
                                        Size, material, what is included or which photo shows what. No links or contact details.
                                        <span x-text="(n || '').length + '/{{ \App\Ai\Support\SellerNote::MAX_LENGTH }}'"></span>
                                    </p>
                                    @error('aiNote') <p class="mt-0.5 text-xs text-red-600 dark:text-red-400" data-test="ai-note-error">{{ $message }}</p> @enderror
                                </div>
                                <button type="button" data-own-loading wire:click="writeWithAi" wire:loading.attr="disabled" wire:target="writeWithAi" data-test="ai-write-btn"
                                        @if (filled($title) || filled($description)) wire:confirm="Replace the title, description and highlights with AI's version from your photos?" @endif
                                        class="rounded-lg bg-violet-700 px-4 py-2 text-xs font-semibold text-white hover:bg-violet-800 disabled:opacity-50">
                                    <span wire:loading.remove wire:target="writeWithAi">Write with AI from my photos</span>
                                    <span wire:loading wire:target="writeWithAi">Starting…</span>
                                </button>
                                <span class="text-[11px] text-zinc-600 dark:text-zinc-400">{{ $this->aiRemaining }} AI uses left today. You can edit everything it writes.</span>
                            @endif
                            @error('ai') <p class="w-full text-xs text-red-600 dark:text-red-400" data-test="ai-error">{{ $message }}</p> @enderror
                        </div>
                    @endif

                    <form wire:submit="saveDetails" class="space-y-5">
                        <div>
                            <label for="prod-title" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Product Title *</label>
                            <input wire:model="title" type="text" id="prod-title" required placeholder="e.g. Men Slim Fit Round Neck Cotton T-Shirt"
                                   class="min-h-12 mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                            <p class="mt-1 text-xs text-zinc-400">Helpful format: [Brand] + [Target Gender] + [Key Style] + [Color/Material] + [Product Type]</p>
                            @error('title') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>

                        <section class="space-y-4 border-t border-zinc-200 pt-4 dark:border-zinc-800">
                            <div class="flex items-center justify-between">
                                <div>
                                    <h3 class="text-lg font-bold text-zinc-900 dark:text-white">Brand</h3>
                                    @error('brand_id') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                                    <p class="text-xs text-zinc-500">Choose the brand printed on the product.</p>
                                </div>
                                <button wire:click="$set('showRequestBrandModal', true)" type="button"
                                        class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300 transition">
                                    + Request New Brand
                                </button>
                            </div>

                            @if (session('brand_requested'))
                                <div class="rounded-lg border border-green-200 bg-green-50 p-3 text-xs text-green-800 dark:border-green-900/50 dark:bg-green-950/30 dark:text-green-300">
                                    {{ session('brand_requested') }}
                                </div>
                            @endif

                            <div class="relative max-w-sm">
                                <input wire:model.live.debounce.200ms="brand_search" type="text" placeholder="Search brands..."
                                       class="min-h-12 block w-full rounded-lg border border-zinc-300 bg-white py-2 pl-9 pr-3 text-xs text-zinc-900 placeholder:text-zinc-400 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                <svg class="pointer-events-none absolute left-3 top-2.5 size-3.5 text-zinc-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                                </svg>
                            </div>

                            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 pt-2">
                                @foreach ($this->availableBrands as $b)
                                    <button wire:click="selectBrand({{ $b->id }})" type="button"
                                            class="flex items-center gap-3 rounded-xl border p-3 transition {{ $brand_id === $b->id ? 'border-zinc-900 bg-zinc-50 ring-2 ring-zinc-900 dark:border-white dark:bg-zinc-800/80 dark:ring-white' : 'border-zinc-200 bg-white hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-900 dark:hover:border-zinc-700' }}">
                                        @if ($b->logoUrl())
                                            <img src="{{ $b->logoUrl() }}" alt="{{ $b->name }}" class="size-7 rounded-md object-contain border border-zinc-200 dark:border-zinc-700" />
                                        @else
                                            <span class="flex size-7 items-center justify-center rounded-md bg-zinc-100 font-bold text-xs text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">
                                                {{ strtoupper(substr($b->name, 0, 2)) }}
                                            </span>
                                        @endif
                                        <div class="text-left">
                                            <div class="font-semibold text-xs text-zinc-900 dark:text-white">{{ $b->name }}</div>
                                            @if ($b->status === BrandStatus::Pending)
                                                <div class="text-[10px] text-amber-500 font-medium">Pending Review</div>
                                            @endif
                                        </div>
                                    </button>
                                @endforeach
                            </div>

                        </section>

                        <div>
                            <label for="prod-desc" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Description *</label>
                            <textarea wire:model="description" id="prod-desc" rows="4" required placeholder="Describe your product materials, fit, care instructions, and warranty..."
                                      class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"></textarea>
                            @error('description') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>


                        @if ($this->selectedVerticalModel?->requires_fssai)
                            <div>
                                <label for="food-mark" class="block text-sm font-medium">Food mark</label>
                                <select id="food-mark" wire:model="food_mark" class="mt-1 min-h-12 w-full rounded-lg border border-zinc-300 px-3 dark:border-zinc-700 dark:bg-zinc-800">
                                    <option value="">None</option>
                                    @foreach (FoodMark::cases() as $mark)
                                        <option value="{{ $mark->value }}">{{ $mark->label() }}</option>
                                    @endforeach
                                </select>
                                @error('food_mark') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        @endif

                        <!-- Package declarations (Legal Metrology) -->
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div>
                                <label for="prod-generic-name" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Generic Name *</label>
                                <input wire:model="generic_name" type="text" id="prod-generic-name" required maxlength="120" placeholder="e.g. Action figure"
                                       class="min-h-12 mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                <p class="mt-1 text-xs text-zinc-400">Common name of the item, as on the pack.</p>
                                @error('generic_name') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="prod-net-qty" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Net Quantity *</label>
                                <input wire:model="net_quantity" type="number" step="any" min="0" id="prod-net-qty" required placeholder="e.g. 1"
                                       class="min-h-12 mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                <p class="mt-1 text-xs text-zinc-400">What one unit contains, as on the pack.</p>
                                @error('net_quantity') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="prod-net-qty-unit" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Unit *</label>
                                <select wire:model="net_quantity_unit" id="prod-net-qty-unit" required
                                        class="min-h-12 mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white">
                                    @foreach (NetQuantityUnit::cases() as $unit)
                                        <option value="{{ $unit->value }}">{{ $unit->label() }}</option>
                                    @endforeach
                                </select>
                                @error('net_quantity_unit') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>
                        </div>

                        <!-- Highlights Bullet Points -->
                        <div>
                            <div class="flex items-center justify-between">
                                <label class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Key Highlights (Bullet Points)</label>
                                <button type="button" wire:click="addHighlight" class="text-xs font-semibold text-emerald-600 hover:underline dark:text-emerald-400">
                                    + Add Point
                                </button>
                            </div>
                            <div class="mt-2 space-y-2">
                                @foreach ($highlights as $hIndex => $highlight)
                                    <div wire:key="hl-{{ $hIndex }}" class="flex items-center gap-2">
                                        <input wire:model="highlights.{{ $hIndex }}" type="text" placeholder="e.g. 100% Breathable Combed Cotton Fabric"
                                               class="min-h-12 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                        @if (count($highlights) > 1)
                                            <button type="button" wire:click="removeHighlight({{ $hIndex }})" class="text-red-500 hover:text-red-700 p-1">
                                                <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                                                </svg>
                                            </button>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        <!-- Dynamic Non-Variant Specifications Generated From Vertical -->
                        @if ($this->selectedVerticalModel)
                            <div class="pt-4 border-t border-zinc-100 dark:border-zinc-800 space-y-4">
                                @foreach ($this->selectedVerticalModel->attributes()->where('is_variant', false)->orderBy('sort_order')->get()->groupBy(fn ($attribute) => $attribute->group ?: 'About the product') as $group => $attributes)
                                    <h4 class="text-sm font-bold text-zinc-900 dark:text-white">{{ $group }}</h4>
                                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        @foreach ($attributes as $specAttr)
                                            <div>
                                                <label class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">
                                                    {{ $specAttr->name }}
                                                    @if ($specAttr->is_required) <span class="text-red-500">*</span> @endif
                                                    @if ($specAttr->unit) <span class="text-zinc-400">({{ $specAttr->unit }})</span> @endif
                                                </label>

                                                @if ($specAttr->type === AttributeType::Select)
                                                    <select wire:model="specs.{{ $specAttr->code }}" {{ $specAttr->is_required ? 'required' : '' }}
                                                            class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-xs text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white">
                                                        <option value="">— Select {{ $specAttr->name }} —</option>
                                                        @foreach ($specAttr->activeOptions() as $opt)
                                                            <option value="{{ $opt['value'] }}">{{ $opt['label'] }}</option>
                                                        @endforeach
                                                    </select>
                                                @elseif ($specAttr->type === AttributeType::MultiSelect)
                                                <select wire:model="specs.{{ $specAttr->code }}" multiple
                                                        class="mt-1 block min-h-12 w-full rounded-lg border border-zinc-300 px-3 dark:border-zinc-700 dark:bg-zinc-800">
                                                    @foreach ($specAttr->activeOptions() as $opt)
                                                        <option value="{{ $opt['value'] }}">{{ $opt['label'] }}</option>
                                                    @endforeach
                                                </select>
                                            @elseif ($specAttr->type === AttributeType::Boolean)
                                                    <select wire:model="specs.{{ $specAttr->code }}"
                                                            class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-xs text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white">
                                                        <option value="">— Select —</option>
                                                        <option value="yes">Yes</option>
                                                        <option value="no">No</option>
                                                    </select>
                                                @elseif ($specAttr->type === AttributeType::Number)
                                                    <input wire:model="specs.{{ $specAttr->code }}" type="number" step="any" inputmode="decimal" {{ $specAttr->is_required ? 'required' : '' }}
                                                           class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-xs text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                                @else
                                                    <input wire:model="specs.{{ $specAttr->code }}" type="text" {{ $specAttr->is_required ? 'required' : '' }} placeholder="Enter {{ $specAttr->name }}..."
                                                           class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-xs text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                                @endif
                                                @if ($specAttr->help)
                                                    <p class="mt-1 text-xs text-zinc-500">{{ $specAttr->help }}</p>
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        <x-personalisation-editor :fields="$personalisationFields" :on="$madeToOrder" />

                        <div class="max-md:sticky max-md:z-20 max-md:bottom-[calc(4.5rem+env(safe-area-inset-bottom))] max-md:-mx-6 max-md:bg-white/95 max-md:px-6 max-md:pb-3 max-md:backdrop-blur max-md:dark:bg-zinc-900/95 flex items-center justify-between gap-2 pt-4 border-t border-zinc-100 dark:border-zinc-800" data-test="step-actions">
                            <button type="button" wire:click="$set('currentStep', 2)" class="rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800 transition max-md:py-3 max-md:text-sm">
                                ← Back to Photos
                            </button>
                            <button type="submit" data-test="step3-next-btn" class="rounded-lg bg-zinc-900 px-5 py-2 text-xs font-semibold text-white max-md:py-3 max-md:text-sm hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100 transition shadow-xs">
                                Continue to Variants →
                            </button>
                        </div>
                    </form>
                </div>
            @endif

            <!-- STEP 4: SIZES AND PRICE -->
            @if ($currentStep === 4)
                <div class="space-y-6">
                    <!-- Variant Options Matrix Selector -->
                    <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-4">
                        <div>
                            <h3 class="text-lg font-bold text-zinc-900 dark:text-white">Step 4: Sizes and Price</h3>
                            <p class="text-xs text-zinc-500">
                                Select options for variant attributes below to automatically generate combination rows.
                            </p>
                        </div>

                        @if ($this->selectedVerticalModel)
                            @php
                                $variantAttributes = $this->selectedVerticalModel->attributes()->where('is_variant', true)->get();
                            @endphp

                            @if ($variantAttributes->isNotEmpty())
                                <div class="space-y-4 pt-2">
                                    @foreach ($variantAttributes as $varAttr)
                                        <div class="rounded-lg border border-zinc-100 p-4 dark:border-zinc-800/80 bg-zinc-50/50 dark:bg-zinc-800/30">
                                            <h4 class="text-xs font-bold text-zinc-900 dark:text-white uppercase tracking-wider">
                                                {{ $varAttr->name }}
                                            </h4>
                                            <div class="mt-2 flex flex-wrap gap-2">
                                                @php
                                                    $draftProd = $draftProductId ? \App\Models\Product::with('variants')->find($draftProductId) : null;
                                                    $availableOpts = $draftProd ? $draftProd->availableOptionsForAttribute($varAttr) : $varAttr->activeOptions();
                                                @endphp
                                                @forelse ($availableOpts as $opt)
                                                    @php
                                                        $isRet = ! empty($opt['is_retired']);
                                                    @endphp
                                                    <label class="flex items-center gap-1.5 rounded-lg border border-zinc-200 bg-white px-2.5 py-1 text-xs font-medium text-zinc-700 cursor-pointer dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300 hover:bg-zinc-50 {{ $isRet ? 'border-amber-300 dark:border-amber-800/80' : '' }}">
                                                        <input type="checkbox"
                                                               wire:click="toggleVariantOption('{{ $varAttr->code }}', '{{ $opt['value'] }}')"
                                                               @checked($this->isVariantOptionSelected($varAttr->code, $opt['value']))
                                                               class="size-3.5 rounded border-zinc-300 text-zinc-900 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800" />
                                                        <span>{{ $opt['label'] }}</span>
                                                        @if ($isRet)
                                                            <span class="text-[9px] font-bold text-amber-600 dark:text-amber-400">(Retired)</span>
                                                        @endif
                                                    </label>
                                                @empty
                                                    <p class="text-xs text-amber-600 dark:text-amber-400">
                                                        No active options configured for {{ $varAttr->name }} yet.
                                                    </p>
                                                @endforelse
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @else
                                <div class="rounded-lg border border-zinc-200 bg-zinc-50/60 p-4 text-xs text-zinc-800 dark:border-zinc-700 dark:bg-zinc-800/40 dark:text-zinc-200">
                                    <div class="flex items-center gap-2 font-semibold">
                                        <svg class="size-4 shrink-0 text-zinc-500 dark:text-zinc-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                        </svg>
                                        One version per product in {{ $this->selectedVerticalModel->name }}
                                    </div>
                                    <p class="mt-1.5 text-zinc-600 dark:text-zinc-400" data-test="single-variant-note">
                                        This category has no options such as size or colour, so this product is sold as a single item. Enter its SKU, MRP, price and stock below.
                                    </p>
                                </div>
                            @endif
                        @endif

                        @error('variantRows')
                            <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <!-- Batch Tools & Generated Grid -->
                    @if (! empty($variantRows))
                        <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-4">
                            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border-b border-zinc-100 dark:border-zinc-800 pb-4">
                                <div>
                                    <h4 class="text-sm font-bold text-zinc-900 dark:text-white">Generated Variant Combinations ({{ count($variantRows) }})</h4>
                                    <p class="text-xs text-zinc-400">Set SKU, MRP, Selling Price, and Stock for each variant.</p>
                                </div>

                                <!-- Batch Apply -->
                                <div class="flex flex-wrap items-center gap-2">
                                    <input wire:model="batch_mrp" type="number" placeholder="Batch MRP ₹" class="w-24 rounded-md border border-zinc-300 bg-white px-2 py-1 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                    <input wire:model="batch_price" type="number" placeholder="Batch Price ₹" class="w-24 rounded-md border border-zinc-300 bg-white px-2 py-1 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                    <input wire:model="batch_stock" type="number" placeholder="Batch Stock" class="w-20 rounded-md border border-zinc-300 bg-white px-2 py-1 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                    <button wire:click="applyToAll" type="button" class="rounded-md bg-zinc-800 px-3 py-1 text-xs font-semibold text-white hover:bg-zinc-700">
                                        Apply to All
                                    </button>
                                </div>
                            </div>

                            <div class="space-y-4">
                                @foreach ($variantRows as $idx => $row)
                                    <div class="grid gap-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700 sm:grid-cols-2" wire:key="row-{{ $row['key'] }}">
                                        <div>
                                            <strong>{{ $this->variantLabel($row['variant_attributes'] ?? []) }}</strong>
                                        </div>
                                        <div>
                                            <label for="variant-seller-sku-{{ $idx }}" class="mb-1 block text-xs font-medium">Seller SKU</label>
                                            <input id="variant-seller-sku-{{ $idx }}" wire:model="variantRows.{{ $idx }}.sku" type="text" placeholder="e.g. SKU-123"
                                                   class="min-h-12 w-full rounded-md border border-zinc-300 px-2 py-1 text-xs font-mono dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                            @error("variantRows.{$idx}.sku") <p class="text-[10px] text-red-600 dark:text-red-400 mt-0.5">{{ $message }}</p> @enderror
                                        </div>
                                        <div>
                                            <label for="variant-mrp-{{ $idx }}" class="mb-1 block text-xs font-medium">MRP</label>
                                            <input id="variant-mrp-{{ $idx }}" wire:model="variantRows.{{ $idx }}.mrp" inputmode="decimal" type="number" step="0.01" min="1" placeholder="₹"
                                                   class="min-h-12 w-full rounded-md border border-zinc-300 px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                            @error("variantRows.{$idx}.mrp") <p class="text-[10px] text-red-600 dark:text-red-400 mt-0.5">{{ $message }}</p> @enderror
                                        </div>
                                        <div>
                                            <label for="variant-selling-price-{{ $idx }}" class="mb-1 block text-xs font-medium">Selling price</label>
                                            <input id="variant-selling-price-{{ $idx }}" wire:model.live.debounce.300ms="variantRows.{{ $idx }}.selling_price" inputmode="decimal" type="number" step="0.01" min="1" placeholder="₹"
                                                   class="min-h-12 w-full rounded-md border border-zinc-300 px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                            @error("variantRows.{$idx}.selling_price") <p class="text-[10px] text-red-600 dark:text-red-400 mt-0.5">{{ $message }}</p> @enderror

                                            @php
                                                $rowPrice = $variantRows[$idx]['selling_price'] ?? 0;
                                                $rowWeight = ! empty($variantRows[$idx]['weight']) ? (float) $variantRows[$idx]['weight'] : null;
                                                $rowPreview = $this->getFeePreview($rowPrice, $this->vertical_id, $rowWeight);
                                            @endphp
                                            @if ($rowPreview)
                                                <div x-data="{ open: false }" class="mt-1">
                                                    <div class="flex items-center gap-1 text-[10px] text-emerald-600 dark:text-emerald-400 font-semibold">
                                                        <span>≈ {{ $rowPreview->netPayout->format() }}</span>
                                                        <button type="button" @click="open = !open" class="text-zinc-400 hover:text-zinc-600 font-normal underline">(?)</button>
                                                    </div>
                                                    <div x-show="open" x-cloak class="absolute z-20 mt-1 w-48 rounded-lg border border-zinc-200 bg-white p-2 text-[10px] shadow-lg space-y-1 text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                                                        <div class="flex justify-between"><span>Commission:</span><span class="text-red-600">-{{ $rowPreview->commission->format() }}</span></div>
                                                        <div class="flex justify-between"><span>Closing Fee:</span><span class="text-red-600">-{{ $rowPreview->closingFee->format() }}</span></div>
                                                        <div class="flex justify-between"><span>Shipping:</span><span class="text-red-600">-{{ $rowPreview->shippingFee->format() }}</span></div>
                                                        <div class="flex justify-between"><span>Taxes:</span><span class="text-red-600">-{{ $rowPreview->gstOnFees->add($rowPreview->tcs, $rowPreview->tds)->format() }}</span></div>
                                                        <div class="border-t pt-0.5 text-[9px] text-zinc-400 italic">Final amount depends on delivery location.</div>
                                                    </div>
                                                </div>
                                            @endif
                                        </div>
                                        <div>
                                            <label for="variant-stock-{{ $idx }}" class="mb-1 block text-xs font-medium">Stock</label>
                                            <input id="variant-stock-{{ $idx }}" wire:model="variantRows.{{ $idx }}.stock" inputmode="numeric" type="number" min="0" placeholder="Qty"
                                                   class="min-h-12 w-full rounded-md border border-zinc-300 px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                            @error("variantRows.{$idx}.stock") <p class="text-[10px] text-red-600 dark:text-red-400 mt-0.5">{{ $message }}</p> @enderror
                                        </div>
                                        <div>
                                            <label for="variant-barcode-{{ $idx }}" class="mb-1 block text-xs font-medium">Barcode</label>
                                            <input id="variant-barcode-{{ $idx }}" wire:model="variantRows.{{ $idx }}.barcode" inputmode="numeric" type="text" placeholder="EAN / UPC"
                                                   class="min-h-12 w-full rounded-md border border-zinc-300 px-2 py-1 text-xs font-mono dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                                        </div>
                                        <div>
                                            @if (! ($row['key'] === $this::SINGLE_VARIANT_KEY && empty($row['variant_attributes'])))
                                            <button type="button" wire:click="removeVariantRow({{ $idx }})"
                                                    class="text-zinc-400 hover:text-red-600 transition" title="Remove this variant">
                                                <svg class="size-4 inline" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                </svg>
                                            </button>
                                            @endif
                                        </div>

                                        <div class="sm:col-span-2">
                                            <div class="grid gap-3 sm:grid-cols-4">
                                                @foreach (['net_quantity' => 'Net quantity', 'max_per_order' => 'Max per order', 'weight' => 'Weight (kg)'] as $field => $label)
                                                    <label class="text-xs font-medium">
                                                        {{ $label }}
                                                        <input wire:model="variantRows.{{ $idx }}.{{ $field }}" type="number"
                                                               inputmode="{{ $field === 'max_per_order' ? 'numeric' : 'decimal' }}" min="0"
                                                               step="{{ $field === 'max_per_order' ? '1' : 'any' }}"
                                                               class="mt-1 block min-h-12 w-full rounded-md border border-zinc-300 px-2 dark:border-zinc-700 dark:bg-zinc-800" />
                                                        @error("variantRows.{$idx}.{$field}") <span class="text-red-600">{{ $message }}</span> @enderror
                                                    </label>
                                                    @if ($field === 'net_quantity')
                                                        <label class="text-xs font-medium">
                                                            Unit
                                                            <select wire:model="variantRows.{{ $idx }}.net_quantity_unit" class="mt-1 block min-h-12 w-full rounded-md border border-zinc-300 px-2 dark:border-zinc-700 dark:bg-zinc-800">
                                                                <option value="">Use product default</option>
                                                                @foreach (NetQuantityUnit::cases() as $unit)
                                                                    <option value="{{ $unit->value }}">{{ $unit->label() }}</option>
                                                                @endforeach
                                                            </select>
                                                            @error("variantRows.{$idx}.net_quantity_unit") <span class="text-red-600">{{ $message }}</span> @enderror
                                                        </label>
                                                    @endif
                                                @endforeach
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <div class="max-md:sticky max-md:z-20 max-md:bottom-[calc(4.5rem+env(safe-area-inset-bottom))] max-md:-mx-6 max-md:bg-white/95 max-md:px-6 max-md:pb-3 max-md:backdrop-blur max-md:dark:bg-zinc-900/95 flex items-center justify-between gap-2 pt-4 border-t border-zinc-100 dark:border-zinc-800" data-test="step-actions">
                        <button type="button" wire:click="$set('currentStep', 3)" class="rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800 transition max-md:py-3 max-md:text-sm">
                            ← Back to Details
                        </button>
                        <button type="button" wire:click="saveVariants" data-test="step4-next-btn" class="rounded-lg bg-zinc-900 px-5 py-2 text-xs font-semibold text-white max-md:py-3 max-md:text-sm hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-100 transition shadow-xs">
                            Continue to Review →
                        </button>
                    </div>
                </div>
            @endif

            <!-- STEP 5: REVIEW, VALIDATION CHECKLIST & SUBMIT -->
            @if ($currentStep === 5)
                <div class="space-y-6">
                    <!-- Validation Checklist -->
                    <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-4">
                        <h3 class="text-lg font-bold text-zinc-900 dark:text-white">Step 5: Review & Submit</h3>
                        @php $reviewPhotos = $this->draftPhotos(); @endphp
                        <p class="text-xs text-zinc-500">Check your product details below. Verify all fields pass catalog quality requirements.</p>

                        <div class="rounded-lg border border-zinc-200 divide-y divide-zinc-200 dark:border-zinc-800 dark:divide-zinc-800 text-xs">
                            <div class="flex items-center justify-between p-3">
                                <div class="flex items-center gap-2">
                                    <span class="size-2 rounded-full {{ $vertical_id ? 'bg-emerald-500' : 'bg-red-500' }}"></span>
                                    <span>Vertical: <strong>{{ $this->selectedVerticalModel?->name ?? 'None' }}</strong></span>
                                </div>
                                <button type="button" wire:click="$set('currentStep', 1)" class="font-semibold text-emerald-600 hover:underline">Change</button>
                            </div>

                            <div class="flex items-center justify-between p-3">
                                <div class="flex items-center gap-2">
                                    <span class="size-2 rounded-full {{ $brand_id ? 'bg-emerald-500' : 'bg-red-500' }}"></span>
                                    <span>Brand: <strong>{{ $this->selectedBrandModel?->name ?? 'None' }}</strong></span>
                                </div>
                                <button type="button" wire:click="$set('currentStep', 3)" class="font-semibold text-emerald-600 hover:underline">Change</button>
                            </div>

                            <div class="flex items-center justify-between p-3">
                                <div class="flex items-center gap-2">
                                    <span class="size-2 rounded-full {{ $reviewPhotos->isNotEmpty() ? 'bg-emerald-500' : 'bg-red-500' }}"></span>
                                    <span>Photos: <strong>{{ $reviewPhotos->count() }}</strong></span>
                                </div>
                                <button type="button" wire:click="$set('currentStep', 2)" class="font-semibold text-emerald-600 hover:underline">Edit</button>
                            </div>

                            <div class="flex items-center justify-between p-3">
                                <div class="flex items-center gap-2">
                                    <span class="size-2 rounded-full {{ strlen($title) >= 5 ? 'bg-emerald-500' : 'bg-red-500' }}"></span>
                                    <span>Title: <strong>{{ $title ?: 'Missing' }}</strong></span>
                                </div>
                                <button type="button" wire:click="$set('currentStep', 3)" class="font-semibold text-emerald-600 hover:underline">Edit</button>
                            </div>

                            @php
                                $netQuantityLabel = is_numeric($net_quantity) && (float) $net_quantity > 0
                                    ? NetQuantityUnit::format($net_quantity, NetQuantityUnit::tryFrom($net_quantity_unit))
                                    : null;
                            @endphp
                            <div class="flex items-center justify-between p-3">
                                <div class="flex items-center gap-2">
                                    <span class="size-2 rounded-full {{ filled($generic_name) && $netQuantityLabel ? 'bg-emerald-500' : 'bg-red-500' }}"></span>
                                    <span>Generic name: <strong>{{ $generic_name ?: 'Missing' }}</strong> &bull; Net quantity: <strong>{{ $netQuantityLabel ?? 'Missing' }}</strong></span>
                                </div>
                                <button type="button" wire:click="$set('currentStep', 3)" class="font-semibold text-emerald-600 hover:underline">Edit</button>
                            </div>

                            <div class="flex items-center justify-between p-3">
                                <div class="flex items-center gap-2">
                                    <span class="size-2 rounded-full {{ ! empty($variantRows) ? 'bg-emerald-500' : 'bg-red-500' }}"></span>
                                    <span>Variants: <strong>{{ count($variantRows) }} combinations ready</strong></span>
                                </div>
                                <button type="button" wire:click="$set('currentStep', 4)" class="font-semibold text-emerald-600 hover:underline">Edit</button>
                            </div>

                            <div class="flex items-center justify-between p-3">
                                <div class="flex items-center gap-2">
                                    <span class="size-2 rounded-full {{ filled($declaration['country_of_origin']) ? 'bg-emerald-500' : 'bg-red-500' }}"></span>
                                    <span>Country of origin: <strong>{{ Countries::name($declaration['country_of_origin']) ?? 'Missing' }}</strong> &bull; Manufacturer: <strong>{{ $declaration['manufacturer_name'] ?: 'Missing' }}</strong></span>
                                </div>
                            </div>
                        </div>

                        <!-- Customer Preview Card -->
                        <div class="pt-4 border-t border-zinc-100 dark:border-zinc-800">
                            <h4 class="text-xs font-bold uppercase tracking-wider text-zinc-400">Customer Preview</h4>
                            <div class="mt-3 flex flex-col md:flex-row gap-6 rounded-xl border border-zinc-200 p-6 bg-zinc-50/50 dark:border-zinc-800 dark:bg-zinc-800/30">
                                @if ($reviewPhotos->isNotEmpty())
                                    <img src="{{ $reviewPhotos->first()->url() }}" alt="{{ $title }}" class="size-36 shrink-0 rounded-lg border border-zinc-200 object-cover dark:border-zinc-700" />
                                @else
                                    <div class="size-36 shrink-0 rounded-lg bg-zinc-200 dark:bg-zinc-700 flex items-center justify-center font-bold text-zinc-400 text-xs">
                                        Product Photo
                                    </div>
                                @endif

                                <div class="flex-1 space-y-2">
                                    <span class="text-xs font-bold uppercase tracking-wider text-zinc-400">{{ $this->selectedBrandModel?->name }}</span>
                                    <h3 class="text-base font-bold text-zinc-900 dark:text-white">{{ $title }}</h3>
                                    <p class="text-xs text-zinc-600 dark:text-zinc-300 line-clamp-2">{{ $description }}</p>

                                    @if (! empty($variantRows))
                                        <div class="pt-2 text-sm font-bold text-zinc-900 dark:text-white">
                                            ₹{{ number_format((float) ($variantRows[0]['selling_price'] ?: 0), 2) }}
                                            @if ((float) ($variantRows[0]['mrp'] ?: 0) > (float) ($variantRows[0]['selling_price'] ?: 0))
                                                <span class="text-xs font-normal line-through text-zinc-400 ml-2">₹{{ number_format((float) $variantRows[0]['mrp'], 2) }}</span>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <ul class="space-y-2 text-sm">
                            @foreach ($variantRows as $row)
                                <li>
                                    <strong>{{ $this->variantLabel($row['variant_attributes'] ?? []) }}</strong>
                                    &middot; {{ NetQuantityUnit::format(($row['net_quantity'] ?? '') ?: $net_quantity, NetQuantityUnit::tryFrom(($row['net_quantity_unit'] ?? '') ?: $net_quantity_unit)) }}
                                    &middot; ₹{{ number_format((float) $row['selling_price'], 2) }}
                                    &middot; Max {{ ($row['max_per_order'] ?? '') ?: config('catalog.max_per_order_default') }} per order
                                </li>
                            @endforeach
                        </ul>

                        <x-declaration-form :declaration="$declaration" :requires-bis="(bool) $this->selectedVerticalModel?->requires_bis" :requires-fssai="(bool) $this->selectedVerticalModel?->requires_fssai" />

                        <div class="max-md:sticky max-md:z-20 max-md:bottom-[calc(4.5rem+env(safe-area-inset-bottom))] max-md:-mx-6 max-md:bg-white/95 max-md:px-6 max-md:pb-3 max-md:backdrop-blur max-md:dark:bg-zinc-900/95 flex items-center justify-between gap-2 pt-6 border-t border-zinc-100 dark:border-zinc-800" data-test="step-actions">
                            <button type="button" wire:click="saveDraftAndClose" data-test="save-draft-btn"
                                    class="rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800 transition max-md:py-3 max-md:text-sm">
                                Save as Draft
                            </button>
                            <button wire:click="submitToQc" type="button" data-test="submit-to-qc-btn"
                                    class="rounded-lg bg-emerald-600 px-6 py-2.5 text-xs font-bold text-white hover:bg-emerald-700 transition shadow-xs max-md:py-3 max-md:text-sm">
                                Submit Product for Admin QC →
                            </button>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    @endif

    <!-- QUICK SELL MODAL (For existing catalog variant) -->
    @if ($showQuickSellModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true">
            <div wire:click="$set('showQuickSellModal', false)" class="fixed inset-0 bg-zinc-950/60 backdrop-blur-xs"></div>

            <div class="relative max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl border border-zinc-200 bg-white p-6 shadow-xl dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex items-center justify-between pb-4 border-b border-zinc-100 dark:border-zinc-800">
                    <h3 class="text-lg font-bold text-zinc-900 dark:text-white">List Existing Product</h3>
                    <button wire:click="$set('showQuickSellModal', false)" type="button" class="text-zinc-400 hover:text-zinc-600 dark:hover:text-zinc-200">
                        <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                    </button>
                </div>

                <form wire:submit="submitQuickSell" class="mt-4 space-y-4">
                    <div>
                        <label for="q-sku" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Your Seller SKU *</label>
                        <input wire:model="quick_sku" type="text" id="q-sku" required
                               class="mt-1 block w-full rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-mono dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('quick_sku') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label for="q-mrp" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">MRP (₹) *</label>
                            <input wire:model="quick_mrp" type="number" step="0.01" min="1" id="q-mrp" required placeholder="999.00"
                                   class="mt-1 block w-full rounded-lg border border-zinc-300 px-3 py-1.5 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                            @error('quick_mrp') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label for="q-price" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Selling Price (₹) *</label>
                            <input wire:model.live.debounce.300ms="quick_price" type="number" step="0.01" min="1" id="q-price" required placeholder="799.00"
                                   class="mt-1 block w-full rounded-lg border border-zinc-300 px-3 py-1.5 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                            @error('quick_price') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror

                            @php
                                $quickPreview = $this->getFeePreview($this->quick_price, \App\Models\ProductVariant::with('product')->find($selectedVariantId)?->product?->vertical_id);
                            @endphp
                            @if ($quickPreview)
                                <div x-data="{ open: false }" class="mt-2 text-xs">
                                    <div class="flex items-center justify-between text-[11px] text-emerald-600 dark:text-emerald-400 font-bold">
                                        <span>You'll receive ≈ {{ $quickPreview->netPayout->format() }}</span>
                                        <button type="button" @click="open = !open" class="text-zinc-500 hover:text-zinc-800 dark:text-zinc-400 underline text-[10px] font-normal">
                                            <span x-text="open ? 'Hide' : 'Details'"></span>
                                        </button>
                                    </div>
                                    <div x-show="open" x-cloak class="mt-1.5 rounded-lg border border-zinc-200 bg-zinc-50 p-2 text-[10px] space-y-1 text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                                        <div class="flex justify-between"><span>Commission ({{ number_format($quickPreview->commissionRateBps / 100, 2) }}%):</span><span class="font-mono text-red-600">-{{ $quickPreview->commission->format() }}</span></div>
                                        <div class="flex justify-between"><span>Closing Fee:</span><span class="font-mono text-red-600">-{{ $quickPreview->closingFee->format() }}</span></div>
                                        <div class="flex justify-between"><span>Shipping (National):</span><span class="font-mono text-red-600">-{{ $quickPreview->shippingFee->format() }}</span></div>
                                        <div class="flex justify-between"><span>Taxes on Fees & TDS:</span><span class="font-mono text-red-600">-{{ $quickPreview->gstOnFees->add($quickPreview->tcs, $quickPreview->tds)->format() }}</span></div>
                                        <div class="pt-1 border-t border-zinc-200 dark:border-zinc-700 text-zinc-400 italic">Final amount depends on delivery location.</div>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>

                    <div>
                        <label for="q-stock" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Available Stock *</label>
                        <input wire:model="quick_stock" type="number" min="0" id="q-stock" required
                               class="mt-1 block w-full rounded-lg border border-zinc-300 px-3 py-1.5 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('quick_stock') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="q-max-per-order" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Maximum per order</label>
                        <input wire:model="quick_max_per_order" type="number" inputmode="numeric" min="1" max="65535" id="q-max-per-order"
                               placeholder="{{ config('catalog.max_per_order_default') }}"
                               class="mt-1 min-h-12 block w-full rounded-lg border border-zinc-300 px-3 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('quick_max_per_order') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <x-declaration-form :declaration="$declaration" :requires-bis="$this->quickSellRequiresBis" :requires-fssai="$this->quickSellRequiresFssai" />

                    <div class="flex justify-end gap-3 pt-4 border-t border-zinc-100 dark:border-zinc-800">
                        <button type="button" wire:click="$set('showQuickSellModal', false)" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800 transition">
                            Cancel
                        </button>
                        <button type="submit" data-test="confirm-quick-sell-btn" class="rounded-lg bg-emerald-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700 transition shadow-xs">
                            Start Selling (Live Immediately)
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- INLINE REQUEST BRAND MODAL -->
    @if ($showRequestBrandModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true">
            <div wire:click="$set('showRequestBrandModal', false)" class="fixed inset-0 bg-zinc-950/60 backdrop-blur-xs"></div>

            <div class="relative w-full max-w-md rounded-xl border border-zinc-200 bg-white p-6 shadow-xl dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex items-center justify-between pb-4 border-b border-zinc-100 dark:border-zinc-800">
                    <h3 class="text-lg font-bold text-zinc-900 dark:text-white">Request Brand Approval</h3>
                    <button wire:click="$set('showRequestBrandModal', false)" type="button" class="text-zinc-400 hover:text-zinc-600 dark:hover:text-zinc-200">
                        <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                    </button>
                </div>

                <form wire:submit="requestNewBrand" class="mt-4 space-y-4">
                    <div>
                        <label for="new-brand-name" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Brand Name *</label>
                        <input wire:model="new_brand_name" type="text" id="new-brand-name" required placeholder="e.g. MyBrand"
                               class="mt-1 block w-full rounded-lg border border-zinc-300 px-3 py-1.5 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        @error('new_brand_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Brand Logo (Optional)</label>
                        <input wire:model="new_brand_logo" type="file" accept="image/*" class="mt-1 block w-full text-xs text-zinc-500 file:mr-3 file:py-1 file:px-3 file:rounded-md file:border-0 file:bg-zinc-100 file:text-xs" />
                        @error('new_brand_logo') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="flex justify-end gap-3 pt-4 border-t border-zinc-100 dark:border-zinc-800">
                        <button type="button" wire:click="$set('showRequestBrandModal', false)" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800 transition">
                            Cancel
                        </button>
                        <button type="submit" class="rounded-lg bg-zinc-900 px-4 py-1.5 text-xs font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900 transition">
                            Submit Request
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>

