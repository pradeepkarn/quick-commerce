<?php

namespace App\SEO\Services;

use App\Content\Models\ContentPage;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\Vertical;
use App\SEO\Support\TitlePattern;
use Closure;
use Illuminate\Support\Str;

/**
 * The title and description each page kind gets when no admin has set its own: the admin's pattern for that kind
 * (Admin → SEO) when there is one, otherwise the built-in wording. The storefront pages and the admin SEO editor
 * both read them here, so the editor's "automatic" placeholder is what the page really prints.
 */
class SeoDefaults
{
    public const ALL_PRODUCTS_DESCRIPTION = 'Explore curated products from trusted independent sellers with fast delivery and verified buyer protection.';

    public function __construct(
        protected SeoSettingsService $settings
    ) {}

    /**
     * Built in: "{Brand} {Product title}" unless the title already names the brand; the description is the
     * product's own, or its highlights.
     *
     * @return array{title: string, description: ?string}
     */
    public function product(Product $product): array
    {
        $brand = $product->brand?->name;
        $title = $product->title;
        if (filled($brand) && ! Str::contains($title, $brand, ignoreCase: true)) {
            $title = "{$brand} {$title}";
        }

        $description = $product->description;
        if (blank($description) && ! empty($product->highlights)) {
            $description = implode('. ', (array) $product->highlights);
        }

        return $this->withPatterns('product', $title, $description, fn () => $this->productValues($product));
    }

    /**
     * @return array{title: string, description: ?string}
     */
    public function category(Category $category): array
    {
        return $this->withPatterns(
            'category',
            $category->name,
            "Shop {$category->name} online. Browse verified deals, wide selections, and fast delivery.",
            fn () => $this->categoryValues($category),
        );
    }

    /**
     * @return array{title: string, description: ?string}
     */
    public function vertical(Vertical $vertical): array
    {
        return $this->withPatterns(
            'vertical',
            $vertical->name,
            "Shop {$vertical->name} online. Discover premium selections and verified seller deals.",
            fn () => $this->verticalValues($vertical),
        );
    }

    /**
     * @return array{title: string, description: ?string}
     */
    public function seller(SellerProfile $seller): array
    {
        return $this->withPatterns(
            'seller',
            $seller->store_name,
            "Verified seller {$seller->store_name} on ".brand_name().'. View merchant ratings, contact details and business information.',
            fn () => $this->sellerValues($seller),
        );
    }

    /**
     * CMS pages: the home page is titled by the site name alone; other pages by their own title, with no
     * description unless an admin writes one.
     *
     * @return array{title: ?string, description: ?string}
     */
    public function contentPage(ContentPage $page): array
    {
        if ($page->isHome()) {
            return ['title' => null, 'description' => $this->homeDescription()];
        }

        return ['title' => $page->title, 'description' => null];
    }

    /**
     * The home page's description when its CMS page has none: the site description from Admin → SEO, or the
     * built-in sentence. (It is not used on other pages: one description repeated across pages hurts them.)
     */
    public function homeDescription(): string
    {
        return $this->settings->get()['default_description']
            ?: 'Shop from verified sellers across India with cash on delivery and easy returns on '.brand_name().'.';
    }

    /**
     * Fixed pages, by route name (SeoSubjectType::ROUTES).
     *
     * @return array{title: string, description: string}
     */
    public function route(string $routeName): array
    {
        return match ($routeName) {
            'products.index' => ['title' => 'Browse Products', 'description' => self::ALL_PRODUCTS_DESCRIPTION],
            'grievance-officer' => [
                'title' => 'Grievance Officer',
                'description' => 'Grievance Officer and consumer protection compliance details for '.brand_name().'.',
            ],
            'bulk-orders' => [
                'title' => 'Bulk & Corporate Gifts: Personalised Lamps',
                'description' => 'Corporate and bulk gifting from '.brand_name().': personalised LED lamps with your logo or each person\'s name, GST invoice, delivery across India. Send an enquiry for 10 or more pieces.',
            ],
            'personalised-lamps' => [
                'title' => 'Personalised LED Photo Lamps with Names',
                'description' => 'How personalised LED acrylic lamps work: your photo turned into glowing line art, your names and date engraved in clear acrylic. Designs, sizes and gift ideas on '.brand_name().'.',
            ],
            'sell' => [
                'title' => 'Sell Toys and Baby Products Online in India',
                'description' => 'Sell on '.brand_name().': parents shopping for toys and baby products, courier pickup from your address and weekly payouts for closed orders.',
            ],
            default => ['title' => '', 'description' => ''],
        };
    }

    /**
     * A real record of a page kind and its placeholder values, for the live example next to a pattern.
     *
     * @return array{name: string, values: array<string, string|null>}|null
     */
    public function sample(string $kind): ?array
    {
        [$name, $values] = match ($kind) {
            'product' => ($p = Product::with(['brand', 'vertical.category'])->where('qc_status', ProductQcStatus::Approved)->first() ?? Product::with(['brand', 'vertical.category'])->first())
                ? [$p->title, $this->productValues($p)] : [null, []],
            'category' => ($c = Category::with('parent')->whereNotNull('parent_id')->first() ?? Category::first())
                ? [$c->name, $this->categoryValues($c)] : [null, []],
            'vertical' => ($v = Vertical::with('category')->first()) ? [$v->name, $this->verticalValues($v)] : [null, []],
            'seller' => ($s = SellerProfile::where('status', SellerStatus::Approved)->whereNotNull('store_name')->first())
                ? [$s->store_name, $this->sellerValues($s)] : [null, []],
            default => [null, []],
        };

        return $name === null ? null : ['name' => $name, 'values' => [...$values, 'site' => brand_name()]];
    }

    /**
     * @return array<string, string|null>
     */
    protected function productValues(Product $product): array
    {
        return [
            'title' => $product->title,
            'brand' => $product->brand?->name,
            'category' => $product->vertical->category->name ?? $product->vertical?->name,
        ];
    }

    /**
     * @return array<string, string|null>
     */
    protected function categoryValues(Category $category): array
    {
        return ['name' => $category->name, 'parent' => $category->parent?->name];
    }

    /**
     * @return array<string, string|null>
     */
    protected function verticalValues(Vertical $vertical): array
    {
        return ['name' => $vertical->name, 'parent' => $vertical->category?->name];
    }

    /**
     * @return array<string, string|null>
     */
    protected function sellerValues(SellerProfile $seller): array
    {
        return ['store' => $seller->store_name];
    }

    /**
     * The kind's patterns over the built-in text. Placeholder values are only looked up when a pattern exists.
     *
     * @param  Closure(): array<string, string|null>  $values
     * @return array{title: string, description: ?string}
     */
    protected function withPatterns(string $kind, string $title, ?string $description, Closure $values): array
    {
        $titlePattern = $this->settings->pattern($kind, 'title');
        $descriptionPattern = $this->settings->pattern($kind, 'description');

        if ($titlePattern === null && $descriptionPattern === null) {
            return ['title' => $title, 'description' => $description];
        }

        $filled = [...$values(), 'site' => brand_name()];

        return [
            'title' => ($titlePattern ? TitlePattern::fill($titlePattern, $filled) : null) ?? $title,
            'description' => ($descriptionPattern ? TitlePattern::fill($descriptionPattern, $filled) : null) ?? $description,
        ];
    }
}
