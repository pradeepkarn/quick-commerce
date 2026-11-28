<?php

namespace Tests\Feature\Seo;

use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Reviews\Enums\ReviewStatus;
use App\Reviews\Models\ProductReview;
use App\Reviews\Services\ReviewSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProductPageSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_page_has_one_product_and_one_breadcrumb_block_matching_the_page(): void
    {
        [$product, $variant] = $this->makeProduct();

        foreach ([[5, 'approved'], [4, 'approved'], [1, 'hidden'], [1, 'rejected']] as $i => [$rating, $status]) {
            ProductReview::create([
                'reviewable_type' => 'product',
                'reviewable_id' => $product->id,
                'user_id' => User::factory()->create()->id,
                'author_name' => "Buyer {$i}",
                'rating' => $rating,
                'comment' => 'Good</script> & fun',
                'status' => ReviewStatus::from($status),
            ]);
        }
        app(ReviewSummaryService::class)->recalculate('product', $product->id);

        $url = route('product.show', ['slug' => $product->slug, 'upid' => $variant->upid]);
        $response = $this->get($url)->assertOk();

        $blocks = $this->jsonLdBlocks($response);
        $this->assertSame(['Product', 'BreadcrumbList'], array_column($blocks, '@type'));

        [$schema, $breadcrumbs] = $blocks;
        $this->assertSame('249.00', $schema['offers']['price']);
        $this->assertSame('https://schema.org/InStock', $schema['offers']['availability']);
        $this->assertSame($url, $schema['offers']['url']);

        // Hidden and rejected reviews count nowhere; the page's rating pill shows the same numbers
        $this->assertSame(4.5, $schema['aggregateRating']['ratingValue']);
        $this->assertSame(2, $schema['aggregateRating']['reviewCount']);
        $this->assertCount(2, $schema['review']);
        $response->assertSee('(2 reviews)');

        // Same names and URLs as the visible breadcrumb nav: home, the category path, the type, the brand's type, the product
        $this->assertSame(['Home', 'Toys', 'Board Games', 'Hasbro Board Games', 'Catan'], array_column($breadcrumbs['itemListElement'], 'name'));
        $this->assertSame(
            [
                route('home'),
                route('products.index', ['category' => 'toys']),
                route('products.index', ['vertical' => 'board-games']),
                route('products.index', ['vertical' => 'board-games', 'brands' => ['hasbro']]),
                $url,
            ],
            array_column($breadcrumbs['itemListElement'], 'item'),
        );
        $response->assertSeeInOrder(['href="'.e(route('home')).'"', 'Home', 'Toys', 'Board Games', 'Hasbro Board Games', 'Catan'], false);

        // The brand link opens that brand's products of this type
        $this->get(route('products.index', ['vertical' => 'board-games', 'brands' => ['hasbro']]))->assertOk()->assertSee('Catan');
    }

    public function test_breadcrumbs_follow_nested_categories_and_leave_out_hidden_ones_and_unbranded(): void
    {
        [$product, $variant] = $this->makeProduct();
        $home = Category::create(['name' => 'Home Decor', 'slug' => 'home-decor', 'is_active' => true]);
        $hidden = Category::create(['name' => 'Hidden Shelf', 'slug' => 'hidden-shelf', 'parent_id' => $home->id, 'is_active' => false]);
        $wall = Category::create(['name' => 'Wall Decor', 'slug' => 'wall-decor', 'parent_id' => $hidden->id, 'is_active' => true]);
        $product->vertical->update(['category_id' => $wall->id]);
        $product->update(['brand_id' => Brand::create(['name' => 'Generic', 'slug' => 'generic', 'status' => BrandStatus::Approved])->id]);

        $response = $this->get(route('product.show', ['slug' => $product->slug, 'upid' => $variant->upid]))->assertOk();
        $breadcrumbs = $this->jsonLdBlocks($response)[1];

        $this->assertSame(['Home', 'Home Decor', 'Wall Decor', 'Board Games', 'Catan'], array_column($breadcrumbs['itemListElement'], 'name'));
    }

    public function test_product_without_reviews_or_listing_has_no_rating_and_no_offer(): void
    {
        [$product, $variant, $listing] = $this->makeProduct();
        $listing->update(['status' => ListingStatus::Inactive]);

        $response = $this->get(route('product.show', ['slug' => $product->slug, 'upid' => $variant->upid]))->assertOk();

        $schema = $this->jsonLdBlocks($response)[0];
        $this->assertSame('Product', $schema['@type']);
        $this->assertArrayNotHasKey('offers', $schema);
        $this->assertArrayNotHasKey('aggregateRating', $schema);
        $this->assertArrayNotHasKey('review', $schema);
    }

    public function test_out_of_stock_product_offer_is_out_of_stock(): void
    {
        [$product, $variant, $listing] = $this->makeProduct();
        $listing->update(['stock' => 0]);

        $response = $this->get(route('product.show', ['slug' => $product->slug, 'upid' => $variant->upid]))->assertOk();

        $this->assertSame('https://schema.org/OutOfStock', $this->jsonLdBlocks($response)[0]['offers']['availability']);
    }

    public function test_home_page_has_organization_only(): void
    {
        $blocks = $this->jsonLdBlocks($this->get(route('home'))->assertOk());

        $this->assertSame(['Organization'], array_column($blocks, '@type'));
        $this->assertSame(brand_name(), $blocks[0]['name']);
        $this->assertSame(route('home'), $blocks[0]['url']);
        $this->assertArrayNotHasKey('potentialAction', $blocks[0]);
    }

    public function test_other_storefront_pages_have_no_product_or_organization_schema(): void
    {
        $this->assertSame([], $this->jsonLdBlocks($this->get(route('products.index'))->assertOk()));
        $this->assertSame([], $this->jsonLdBlocks($this->get(route('cart'))->assertOk()));
    }

    /**
     * Every JSON-LD block on the page, each parsed as strict JSON.
     *
     * @return list<array<string, mixed>>
     */
    private function jsonLdBlocks(TestResponse $response): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $response->getContent(), $matches);

        return array_map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $matches[1]);
    }

    /**
     * @return array{Product, ProductVariant, Listing}
     */
    private function makeProduct(): array
    {
        $category = Category::create(['name' => 'Toys', 'slug' => 'toys', 'is_active' => true]);
        $vertical = Vertical::create([
            'category_id' => $category->id,
            'name' => 'Board Games',
            'slug' => 'board-games',
            'hsn_code' => '9504',
            'gst_rate' => 18.0,
            'is_active' => true,
        ]);
        $brand = Brand::create(['name' => 'Hasbro', 'slug' => 'hasbro', 'status' => BrandStatus::Approved]);
        $seller = SellerProfile::factory()->create([
            'user_id' => User::factory()->create()->id,
            'store_name' => 'Toy Shop',
            'store_slug' => 'toy-shop',
            'status' => SellerStatus::Approved,
        ]);

        $product = Product::create([
            'vertical_id' => $vertical->id,
            'brand_id' => $brand->id,
            'title' => 'Catan',
            'slug' => 'catan',
            'description' => 'Trade, build, settle.',
            'qc_status' => ProductQcStatus::Approved,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'upid' => 'CATAN-STD',
            'variant_key' => 'edition:standard',
            'qc_status' => VariantQcStatus::Approved,
        ]);
        $listing = Listing::create([
            'seller_profile_id' => $seller->id,
            'product_variant_id' => $variant->id,
            'sku' => 'SKU-CATAN',
            'mrp' => 29900,
            'selling_price' => 24900,
            'stock' => 6,
            'status' => ListingStatus::Active,
        ]);

        return [$product->refresh(), $variant, $listing];
    }
}
