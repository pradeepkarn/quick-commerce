<?php

namespace App\SEO\Feeds;

use App\Enums\ListingStatus;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\SEO\Enums\SeoSubjectType;
use App\SEO\SeoData;
use App\SEO\Services\SeoOverrideService;
use App\Services\ProductBuyBoxService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use XMLWriter;

/**
 * The Google Merchant Center product feed (RSS 2.0 with the g: namespace): one item per buyable variant, priced
 * and stocked exactly as its product page shows it (Google rejects items whose page disagrees).
 *
 * A product the seller paused in the last Listing::PAUSED_FEED_DAYS days stays in as out of stock, at its paused
 * price, so Google keeps its approval and shows it again as soon as it is resumed (Google's advice for products that
 * are temporarily unavailable). Offers switched off by an admin or an import have no pause date and are left out.
 */
class GoogleShoppingFeed
{
    /** Descriptions shorter than this get the product's highlights added (Merchant Center asks for fuller details). */
    public const FULL_DESCRIPTION = 150;

    public const CACHE_KEY = 'feeds.google-shopping';

    /** g:return_policy_label of personalised products; the Merchant Center policy "Personalised items" uses it */
    public const PERSONALISED_RETURN_LABEL = 'personalised';

    /** Google reads the feed about daily; prices may move in between, so keep the copy short-lived */
    public const CACHE_SECONDS = 1800;

    public const NAMESPACE = 'http://base.google.com/ns/1.0';

    public function __construct(
        protected ProductBuyBoxService $buyBox,
        protected SeoOverrideService $seoOverrides,
    ) {}

    public function xml(): string
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $this->build());
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function build(): string
    {
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('rss');
        $xml->writeAttribute('version', '2.0');
        $xml->writeAttribute('xmlns:g', self::NAMESPACE);
        $xml->startElement('channel');
        $xml->writeElement('title', brand_name());
        $xml->writeElement('link', url('/'));
        $xml->writeElement('description', 'Products on '.brand_name());

        foreach ($this->items() as $item) {
            $xml->startElement('item');
            foreach ($item as $field => $value) {
                foreach ((array) $value as $one) {
                    str_starts_with($field, 'g:')
                        ? $xml->writeElementNs('g', substr($field, 2), null, (string) $one)
                        : $xml->writeElement($field, (string) $one);
                }
            }
            $xml->endElement();
        }

        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    /**
     * The feed's items as field => value(s), in the order Google lists them.
     *
     * @return list<array<string, string|array<int, string>>>
     */
    public function items(): array
    {
        $hidden = $this->seoOverrides->noindexKeys(SeoSubjectType::Product);
        $categories = Category::query()->get(['id', 'name', 'parent_id'])->keyBy('id');
        $items = [];

        $this->variantsQuery($hidden)->chunk(200, function (Collection $variants) use (&$items, $categories) {
            foreach ($variants as $variant) {
                $listing = $this->buyBox->resolveForVariant($variant);
                $paused = false;
                if (! $listing) {
                    $listing = self::pausedListing($variant);
                    $paused = $listing !== null;
                }

                if ($listing && ($item = $this->item($variant, $listing, $categories, $paused))) {
                    $items[] = $item;
                }
            }
        });

        return $items;
    }

    /**
     * @param  Collection<int, Category>  $categories
     * @return array<string, string|array<int, string>>|null Null when the variant has no photo (Google requires one)
     */
    protected function item(ProductVariant $variant, Listing $listing, Collection $categories, bool $paused = false): ?array
    {
        $product = $variant->product;
        $images = $this->images($variant, $product);
        if ($images->isEmpty()) {
            return null;
        }

        $siblings = $product->variants->where('qc_status', VariantQcStatus::Approved)->count();
        [$color, $size] = $this->colourAndSize($variant);
        $mrp = (int) $listing->mrp;
        $price = (int) $listing->selling_price;
        $gtin = preg_match('/^(\d{8}|\d{12}|\d{13}|\d{14})$/', (string) $variant->barcode) ? (string) $variant->barcode : null;

        $item = [
            'g:id' => $variant->upid,
            'title' => Str::limit($this->title($product, $variant, $siblings), 150, ''),
            'description' => Str::limit($this->description($product), 5000, ''),
            'link' => route('product.show', ['slug' => $product->slug, 'upid' => $variant->upid]),
            'g:image_link' => (string) $images->first(),
            'g:additional_image_link' => $images->slice(1, 10)->values()->all(),
            'g:availability' => ! $paused && $listing->stock > 0 ? 'in_stock' : 'out_of_stock',
            // MRP is the regular price; a lower selling price is the sale price
            'g:price' => $this->money($mrp > $price ? $mrp : $price),
            'g:sale_price' => $mrp > $price ? [$this->money($price)] : [],
            'g:brand' => (string) $product->brand?->name,
            'g:condition' => 'new',
            'g:product_type' => $this->productType($product, $categories),
            'g:google_product_category' => $this->googleCategory($product, $categories),
        ];

        if ($gtin) {
            $item['g:gtin'] = $gtin;
        } else {
            // Own-brand and handmade goods carry no barcode
            $item['g:identifier_exists'] = 'no';
        }

        if ($siblings > 1) {
            $item['g:item_group_id'] = (string) $product->id;
        }
        if ($color) {
            $item['g:color'] = $color;
        }
        if ($size) {
            $item['g:size'] = $size;
        }
        // Made with the customer's names or photos: no change-of-mind returns. Merchant Center has a return policy
        // for this label (Returns & Refunds page, "Items that cannot be returned").
        if ($product->isPersonalised()) {
            $item['g:return_policy_label'] = self::PERSONALISED_RETURN_LABEL;
        }

        return array_filter($item, fn ($value) => $value !== '' && $value !== []);
    }

    /**
     * The offer a recently paused variant is listed with: the lowest paused price from an approved seller.
     */
    public static function pausedListing(ProductVariant $variant): ?Listing
    {
        return $variant->listings()
            ->recentlyPaused()
            ->declarationsMet()
            ->whereHas('sellerProfile', fn ($s) => $s->where('status', SellerStatus::Approved))
            ->with('sellerProfile')
            ->orderBy('selling_price')
            ->first();
    }

    /**
     * Buyable variants: approved, of an approved product not hidden from search engines, sold by an approved seller;
     * plus variants whose seller paused them recently (listed as out of stock).
     *
     * @param  list<string>  $hiddenProductIds
     * @return Builder<ProductVariant>
     */
    protected function variantsQuery(array $hiddenProductIds)
    {
        return ProductVariant::query()
            ->where('qc_status', VariantQcStatus::Approved)
            ->whereNotIn('product_id', $hiddenProductIds)
            ->whereHas('product', fn ($q) => $q->where('qc_status', ProductQcStatus::Approved))
            ->whereHas('listings', fn ($q) => $q
                ->where(fn ($on) => $on->where('status', ListingStatus::Active)->orWhere(fn ($p) => $p->recentlyPaused()))
                ->declarationsMet()
                ->whereHas('sellerProfile', fn ($s) => $s->where('status', SellerStatus::Approved)))
            ->with([
                'product' => fn ($q) => $q->with(['brand', 'vertical', 'variants', 'images' => fn ($i) => $i->where('status', ProductImageStatus::Live)->orderBy('sort_order')]),
                'images' => fn ($i) => $i->where('status', ProductImageStatus::Live)->orderBy('sort_order'),
            ])
            ->orderBy('id');
    }

    /**
     * Photo URLs, the variant's own first, then the product's (primary first); large WebP copies where they exist.
     *
     * @return Collection<int, non-falsy-string>
     */
    protected function images(ProductVariant $variant, Product $product): Collection
    {
        return $variant->images
            ->concat($product->images->whereNull('product_variant_id')->sortByDesc('is_primary'))
            ->map(fn (ProductImage $image) => $image->url(1280))
            ->filter()
            ->unique()
            ->values();
    }

    protected function title(Product $product, ProductVariant $variant, int $siblings): string
    {
        $title = trim($product->title);
        $brand = (string) $product->brand?->name;
        if ($brand !== '' && ! Str::contains($title, $brand, ignoreCase: true)) {
            $title = "{$brand} {$title}";
        }

        // Variants of one product need telling apart
        if ($siblings > 1) {
            $labels = collect($variant->attribute_snapshot ?? [])->pluck('label')->filter()->implode(', ');
            if ($labels !== '') {
                $title .= " ({$labels})";
            }
        }

        return $title;
    }

    /**
     * Plain text: the product's description, else its highlights, else a factual line from what we know.
     */
    protected function description(Product $product): string
    {
        $text = SeoData::plainText($product->description);

        if ($text === null && ! empty($product->highlights)) {
            $text = SeoData::plainText(implode('. ', (array) $product->highlights));
        }

        // A short description gets the product's own highlights after it (Google asks for fuller details);
        // only what the product page already says, nothing invented
        if ($text !== null && mb_strlen($text) < self::FULL_DESCRIPTION && ! empty($product->highlights)) {
            $extra = collect((array) $product->highlights)
                ->map(fn ($h) => SeoData::plainText((string) $h))
                ->filter(fn (?string $h) => $h !== null && ! str_contains(mb_strtolower($text), mb_strtolower(rtrim($h, '.'))))
                ->map(fn (string $h) => preg_match('/[.!?]$/u', $h) ? $h : $h.'.')
                ->implode(' ');
            if ($extra !== '') {
                $text = (preg_match('/[.!?]$/u', $text) ? $text : $text.'.').' '.$extra;
            }
        }

        if ($text === null || mb_strlen($text) < 30) {
            $lead = rtrim($text ?? $product->title);
            $parts = array_filter([
                preg_match('/[.!?]$/u', $lead) ? $lead : "{$lead}.",
                $product->generic_name && $product->brand?->name ? "{$product->generic_name} by {$product->brand->name}." : null,
                $product->vertical?->name ? "Category: {$product->vertical->name}." : null,
            ]);
            $text = implode(' ', $parts);
        }

        return (string) $text;
    }

    /**
     * Google's own category (its taxonomy, as text), for the kinds of product we are sure of; others are left for
     * Google to work out, as before.
     *
     * @param  Collection<int, Category>  $categories
     */
    protected function googleCategory(Product $product, Collection $categories): string
    {
        $text = mb_strtolower($product->title.' '.$this->productType($product, $categories));

        if (preg_match('/(?<![a-z])(lamp|lamps|night light|led light|box light)(?![a-z])/', $text)) {
            return preg_match('/(?<![a-z])plug-?in(?![a-z])/', $text)
                ? 'Home & Garden > Lighting > Night Lights & Ambient Lighting'
                : 'Home & Garden > Lighting > Lamps';
        }
        if (preg_match('/(?<![a-z])toys?(?![a-z])/', $text)) {
            return 'Toys & Games > Toys';
        }

        return '';
    }

    /**
     * "Parent > Category > Vertical"
     *
     * @param  Collection<int, Category>  $categories
     */
    protected function productType(Product $product, Collection $categories): string
    {
        $path = [];
        $category = $categories->get($product->vertical?->category_id);
        for ($depth = 0; $category && $depth < 5; $depth++) {
            array_unshift($path, $category->name);
            $category = $categories->get($category->parent_id);
        }
        if ($product->vertical?->name) {
            $path[] = $product->vertical->name;
        }

        return implode(' > ', $path);
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    protected function colourAndSize(ProductVariant $variant): array
    {
        $color = null;
        $size = null;
        foreach ($variant->attribute_snapshot ?? [] as $code => $attribute) {
            $value = $attribute['label'] ?: $attribute['value'];
            if (in_array(Str::lower((string) $code), ['color', 'colour'], true)) {
                $color = $value;
            } elseif (Str::lower((string) $code) === 'size') {
                $size = $value;
            }
        }

        return [$color, $size];
    }

    /**
     * Paise to "642.00 INR".
     */
    protected function money(int $paise): string
    {
        return number_format($paise / 100, 2, '.', '').' INR';
    }
}
