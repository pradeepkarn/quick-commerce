<?php

namespace Tests\Feature\Seo;

use App\Enums\ProductImageStatus;
use App\Models\Brand;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\Vertical;
use App\Reviews\Models\ProductReview;
use App\Reviews\Models\ReviewSummary;
use App\SEO\Schema\BreadcrumbSchema;
use App\SEO\Schema\JsonLd;
use App\SEO\Schema\ProductSchema;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The builders work on in-memory models, so no database is needed.
 */
class ProductSchemaTest extends TestCase
{
    private const URL = 'https://shop.test/catan/p/UPID1';

    public function test_full_product_with_offer_rating_and_reviews(): void
    {
        $schema = ProductSchema::build(
            $this->product(),
            $this->variant(barcode: '8901234567890'),
            $this->listing(sellingPrice: 129900, stock: 4),
            $this->summary(avg: 4.25, count: 12),
            [$this->review()],
            self::URL,
        );

        $this->assertSame('Product', $schema['@type']);
        $this->assertSame('UPID1', $schema['sku']);
        $this->assertSame('8901234567890', $schema['gtin']);
        $this->assertSame(['@type' => 'Brand', 'name' => 'Hasbro'], $schema['brand']);
        // Variant image first, then the live primary product image; the pending image is left out
        $this->assertSame([asset('storage/products/variant.jpg'), asset('storage/products/primary.jpg')], $schema['image']);

        $offer = $schema['offers'];
        $this->assertSame('1299.00', $offer['price']);
        $this->assertSame('INR', $offer['priceCurrency']);
        $this->assertSame('https://schema.org/InStock', $offer['availability']);
        $this->assertSame(self::URL, $offer['url']);
        $this->assertSame('Toy Shop', $offer['seller']['name']);
        $this->assertSame(route('sellers.show', ['slug' => 'toy-shop']), $offer['seller']['url']);
        $this->assertSame(10, $offer['hasMerchantReturnPolicy']['merchantReturnDays']);

        $this->assertSame(4.3, $schema['aggregateRating']['ratingValue']);
        $this->assertSame(12, $schema['aggregateRating']['reviewCount']);
        $this->assertSame('2026-10-01', $schema['review'][0]['datePublished']);
        $this->assertSame(5, $schema['review'][0]['reviewRating']['ratingValue']);
    }

    public function test_quotes_ampersands_and_script_tags_stay_valid_json_inside_a_script_block(): void
    {
        $product = $this->product(title: 'Men\'s "Pro" Shoes & Socks');
        $listing = $this->listing(sellerName: 'Evil</script><script>alert(1)</script>');
        $review = $this->review(comment: 'Great</script><script>alert(2)</script> & cheap');

        $json = JsonLd::encode(ProductSchema::build($product, $this->variant(), $listing, $this->summary(), [$review], self::URL));

        $this->assertStringNotContainsString('</script>', $json);
        $this->assertStringNotContainsString('<script>', $json);

        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Men\'s "Pro" Shoes & Socks', $decoded['name']);
        $this->assertSame('Evil</script><script>alert(1)</script>', $decoded['offers']['seller']['name']);
    }

    public function test_html_in_review_and_description_becomes_plain_text(): void
    {
        $schema = ProductSchema::build(
            $this->product(description: '<p>Trade &amp; <strong>build</strong></p>'),
            $this->variant(),
            null,
            $this->summary(),
            [$this->review(comment: '<b>Loved</b> it')],
            self::URL,
        );

        $this->assertSame('Trade & build', $schema['description']);
        $this->assertSame('Loved it', $schema['review'][0]['reviewBody']);
    }

    public function test_no_reviews_means_no_rating_or_review(): void
    {
        $schema = ProductSchema::build($this->product(), $this->variant(), $this->listing(), $this->summary(count: 0), [], self::URL);

        $this->assertArrayNotHasKey('aggregateRating', $schema);
        $this->assertArrayNotHasKey('review', $schema);

        $schema = ProductSchema::build($this->product(), $this->variant(), $this->listing(), null, [], self::URL);
        $this->assertArrayNotHasKey('aggregateRating', $schema);
    }

    public function test_out_of_stock_listing_is_marked_out_of_stock(): void
    {
        $schema = ProductSchema::build($this->product(), $this->variant(), $this->listing(stock: 0), null, [], self::URL);

        $this->assertSame('https://schema.org/OutOfStock', $schema['offers']['availability']);
    }

    public function test_no_listing_means_no_offer(): void
    {
        $schema = ProductSchema::build($this->product(), $this->variant(), null, null, [], self::URL);

        $this->assertArrayNotHasKey('offers', $schema);
    }

    public function test_non_returnable_vertical_says_returns_are_not_permitted(): void
    {
        $schema = ProductSchema::build($this->product(returnable: false), $this->variant(), $this->listing(), null, [], self::URL);

        $this->assertSame([
            '@type' => 'MerchantReturnPolicy',
            'applicableCountry' => 'IN',
            'returnPolicyCategory' => 'https://schema.org/MerchantReturnNotPermitted',
        ], $schema['offers']['hasMerchantReturnPolicy']);
    }

    public function test_personalised_product_says_returns_are_not_permitted(): void
    {
        $product = $this->product();
        $product->forceFill(['personalisation' => ['fields' => [['key' => 'name', 'type' => 'text', 'label' => 'Name']]]]);

        $schema = ProductSchema::build($product, $this->variant(), $this->listing(), null, [], self::URL);

        $this->assertSame('https://schema.org/MerchantReturnNotPermitted', $schema['offers']['hasMerchantReturnPolicy']['returnPolicyCategory']);
    }

    public function test_every_offer_has_free_delivery_in_india_and_a_free_return_method(): void
    {
        $offer = ProductSchema::build($this->product(), $this->variant(), $this->listing(), null, [], self::URL)['offers'];

        $this->assertSame(['@type' => 'MonetaryAmount', 'value' => 0, 'currency' => 'INR'], $offer['shippingDetails']['shippingRate']);
        $this->assertSame('IN', $offer['shippingDetails']['shippingDestination']['addressCountry']);
        $this->assertSame(0, $offer['shippingDetails']['deliveryTime']['handlingTime']['minValue']);
        $this->assertSame(5, $offer['shippingDetails']['deliveryTime']['transitTime']['maxValue']);
        $this->assertSame('DAY', $offer['shippingDetails']['deliveryTime']['transitTime']['unitCode']);
        $this->assertSame('https://schema.org/ReturnByMail', $offer['hasMerchantReturnPolicy']['returnMethod']);
        $this->assertSame('https://schema.org/FreeReturn', $offer['hasMerchantReturnPolicy']['returnFees']);
    }

    public function test_vertical_without_its_own_window_uses_the_default(): void
    {
        config(['returns.default_return_window_days' => 7]);

        $schema = ProductSchema::build($this->product(returnDays: null), $this->variant(), $this->listing(), null, [], self::URL);

        $this->assertSame(7, $schema['offers']['hasMerchantReturnPolicy']['merchantReturnDays']);
    }

    public function test_only_gtin_length_barcodes_are_used(): void
    {
        foreach (['SELLER-123', '12345', 'ABCDEFGHIJKLM'] as $barcode) {
            $schema = ProductSchema::build($this->product(), $this->variant(barcode: $barcode), null, null, [], self::URL);
            $this->assertArrayNotHasKey('gtin', $schema, $barcode);
        }
    }

    public function test_paise_conversion(): void
    {
        $this->assertSame('1299.00', ProductSchema::price(129900));
        $this->assertSame('0.99', ProductSchema::price(99));
        $this->assertSame('100000.50', ProductSchema::price(10000050));
    }

    public function test_breadcrumb_positions_follow_the_given_order(): void
    {
        $schema = BreadcrumbSchema::build([
            ['name' => 'Catalog', 'url' => 'https://shop.test/products'],
            ['name' => 'Board Games', 'url' => 'https://shop.test/products?vertical=board-games'],
        ]);

        $this->assertSame('BreadcrumbList', $schema['@type']);
        $this->assertSame([1, 2], array_column($schema['itemListElement'], 'position'));
        $this->assertSame('Board Games', $schema['itemListElement'][1]['name']);
    }

    private function product(
        string $title = 'Catan',
        ?string $description = 'Trade, build, settle.',
        bool $returnable = true,
        ?int $returnDays = 10,
    ): Product {
        $product = (new Product)->forceFill(['title' => $title, 'slug' => 'catan', 'description' => $description]);
        $product->setRelation('brand', (new Brand)->forceFill(['name' => 'Hasbro']));
        $product->setRelation('vertical', (new Vertical)->forceFill(['is_returnable' => $returnable, 'return_window_days' => $returnDays]));
        $product->setRelation('images', collect([
            $this->image('products/other.jpg', primary: false, status: ProductImageStatus::PendingAdd),
            $this->image('products/primary.jpg', primary: true),
        ]));

        return $product;
    }

    private function variant(?string $barcode = null): ProductVariant
    {
        $variant = (new ProductVariant)->forceFill(['upid' => 'UPID1', 'barcode' => $barcode]);
        $variant->setRelation('images', collect([$this->image('products/variant.jpg')]));

        return $variant;
    }

    private function image(string $path, bool $primary = false, ProductImageStatus $status = ProductImageStatus::Live): ProductImage
    {
        return (new ProductImage)->forceFill(['path' => $path, 'is_primary' => $primary, 'status' => $status]);
    }

    private function listing(int $sellingPrice = 49900, int $stock = 3, string $sellerName = 'Toy Shop'): Listing
    {
        $listing = (new Listing)->forceFill(['selling_price' => $sellingPrice, 'stock' => $stock]);
        $listing->setRelation('sellerProfile', (new SellerProfile)->forceFill(['store_name' => $sellerName, 'store_slug' => 'toy-shop']));

        return $listing;
    }

    private function summary(float $avg = 4.0, int $count = 3): ReviewSummary
    {
        return (new ReviewSummary)->forceFill(['rating_avg' => $avg, 'rating_count' => $count]);
    }

    private function review(string $comment = 'Fun for the whole family'): ProductReview
    {
        return (new ProductReview)->forceFill([
            'author_name' => 'Asha',
            'rating' => 5,
            'title' => 'Great game',
            'comment' => $comment,
            'created_at' => Carbon::parse('2026-10-01 10:00:00'),
        ]);
    }
}
