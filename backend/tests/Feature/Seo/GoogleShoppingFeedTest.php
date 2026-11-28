<?php

use App\Catalog\Services\SellerListingPauseService;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\SEO\Enums\SeoSubjectType;
use App\SEO\Feeds\GoogleShoppingFeed;
use App\SEO\Services\SeoOverrideService;
use App\Services\UpidGenerator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

beforeEach(fn () => Cache::forget(GoogleShoppingFeed::CACHE_KEY));

/**
 * A buyable product with a photo.
 */
function feedProduct(array $options = []): Product
{
    $product = makeSearchableProduct(['title' => 'Moon Lamp', 'brand' => 'Glowco', 'category' => 'Lamps', 'vertical' => 'Night Lamps', ...$options]);
    ProductImage::factory()->create(['product_id' => $product->id, 'path' => "product-images/test/{$product->id}.webp"]);

    return $product->fresh(['variants']);
}

/**
 * The feed's items, keyed by g:id.
 *
 * @return array<string, array<string, mixed>>
 */
function feedItems(): array
{
    $response = test()->get(route('feeds.google-shopping'))->assertOk();
    $xml = simplexml_load_string($response->getContent());
    expect($xml)->not->toBeFalse();

    $items = [];
    foreach ($xml->channel->item as $item) {
        $g = $item->children(GoogleShoppingFeed::NAMESPACE);
        $fields = ['title' => (string) $item->title, 'description' => (string) $item->description, 'link' => (string) $item->link];
        foreach ($g as $name => $value) {
            $fields[$name] = isset($fields[$name]) ? [...(array) $fields[$name], (string) $value] : (string) $value;
        }
        $items[$fields['id']] = $fields;
    }

    return $items;
}

test('a buyable product is listed as its product page shows it', function () {
    $product = feedProduct(['mrp' => 150000, 'selling_price' => 120000, 'stock' => 4]);
    $variant = $product->variants->first();

    $response = $this->get(route('feeds.google-shopping'));
    $response->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->assertHeader('X-Robots-Tag', 'noindex');

    $item = feedItems()[$variant->upid];
    expect($item)->toMatchArray([
        'title' => 'Glowco Moon Lamp',
        'link' => route('product.show', ['slug' => $product->slug, 'upid' => $variant->upid]),
        'availability' => 'in_stock',
        'price' => '1500.00 INR',
        'sale_price' => '1200.00 INR',
        'brand' => 'Glowco',
        'condition' => 'new',
        'identifier_exists' => 'no',
        'product_type' => 'Lamps > Night Lamps',
    ])->and($item['image_link'])->toStartWith('http');
});

test('a product sold at MRP has no sale price, and an out-of-stock one says so', function () {
    $variant = feedProduct(['mrp' => 50000, 'selling_price' => 50000, 'stock' => 0])->variants->first();

    $item = feedItems()[$variant->upid];
    expect($item['price'])->toBe('500.00 INR')
        ->and($item)->not->toHaveKey('sale_price')
        ->and($item['availability'])->toBe('out_of_stock');
});

test('personalised products carry the "personalised" return label, others none', function () {
    $plain = feedProduct(['title' => 'Plain'])->variants->first()->upid;
    $personalised = feedProduct(['title' => 'Name Lamp']);
    $personalised->forceFill(['personalisation' => ['fields' => [['key' => 'name', 'type' => 'text', 'label' => 'Name']]]])->save();

    $items = feedItems();
    expect($items[$personalised->variants->first()->upid]['return_policy_label'])->toBe(GoogleShoppingFeed::PERSONALISED_RETURN_LABEL)
        ->and($items[$plain])->not->toHaveKey('return_policy_label');
});

test('a real barcode is sent as GTIN instead of "no identifier"', function () {
    $variant = feedProduct()->variants->first();
    $variant->update(['barcode' => '8901234567890']);

    $item = feedItems()[$variant->upid];
    expect($item['gtin'])->toBe('8901234567890')->and($item)->not->toHaveKey('identifier_exists');
});

test('products that cannot be bought, have no photo or are hidden from search engines are left out', function () {
    $listed = feedProduct(['title' => 'Listed'])->variants->first()->upid;

    $noPhoto = makeSearchableProduct(['title' => 'No Photo'])->variants->first()->upid;

    $unapproved = feedProduct(['title' => 'Pending']);
    $unapproved->update(['qc_status' => ProductQcStatus::QcPending]);

    $paused = feedProduct(['title' => 'Paused']);
    Listing::where('product_variant_id', $paused->variants->first()->id)->update(['status' => ListingStatus::Inactive]);

    $hidden = feedProduct(['title' => 'Hidden']);
    app(SeoOverrideService::class)->save(SeoSubjectType::Product, $hidden->id, null, null, true);

    $items = feedItems();
    expect(array_keys($items))->toBe([$listed])
        ->and($items)->not->toHaveKey($noPhoto);
});

test('a suspended seller\'s listings are left out', function () {
    $product = feedProduct();
    Listing::where('product_variant_id', $product->variants->first()->id)->first()->sellerProfile->update(['status' => SellerStatus::Suspended]);

    expect(feedItems())->toBe([]);
});

test('variants of one product share a group and say which variant they are', function () {
    $product = feedProduct();
    $first = $product->variants->first();
    $first->update(['attribute_snapshot' => ['color' => ['value' => 'blue', 'label' => 'Blue']]]);

    $second = ProductVariant::create([
        'product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_key' => 'red',
        'variant_attributes' => ['color' => 'red'], 'attribute_snapshot' => ['color' => ['value' => 'red', 'label' => 'Red']],
        'qc_status' => VariantQcStatus::Approved,
    ]);
    Listing::create([
        'seller_profile_id' => $first->listings()->first()->seller_profile_id, 'product_variant_id' => $second->id,
        'sku' => 'SKU-'.Str::upper(Str::random(8)), 'mrp' => 150000, 'selling_price' => 130000, 'stock' => 3, 'status' => ListingStatus::Active,
    ]);

    $items = feedItems();
    expect($items[$first->upid]['item_group_id'])->toBe((string) $product->id)
        ->and($items[$second->upid]['item_group_id'])->toBe((string) $product->id)
        ->and($items[$second->upid]['title'])->toBe('Glowco Moon Lamp (Red)')
        ->and($items[$second->upid]['color'])->toBe('Red')
        ->and($items[$second->upid]['sale_price'])->toBe('1300.00 INR');
});

test('a product without a description gets a plain factual one', function () {
    $product = feedProduct();
    $product->update(['description' => '', 'highlights' => [], 'generic_name' => 'Night Lamp']);

    expect(feedItems()[$product->variants->first()->upid]['description'])
        ->toBe('Moon Lamp. Night Lamp by Glowco. Category: Night Lamps.');

    Cache::forget(GoogleShoppingFeed::CACHE_KEY);
    $product->update(['description' => '<p>A <b>soft</b> glow for bedtime stories and quiet nights.</p>']);
    expect(feedItems()[$product->variants->first()->upid]['description'])->toBe('A soft glow for bedtime stories and quiet nights.');
});

test('a product its seller paused stays in the feed as out of stock, and its page says the same', function () {
    $product = feedProduct(['mrp' => 150000, 'selling_price' => 120000, 'stock' => 4]);
    $variant = $product->variants->first();
    $listing = $variant->listings()->first();

    app(SellerListingPauseService::class)->pause($listing->sellerProfile, $product);
    expect($listing->fresh()->paused_at)->not->toBeNull();

    Cache::forget(GoogleShoppingFeed::CACHE_KEY);
    $item = feedItems()[$variant->upid];
    expect($item['availability'])->toBe('out_of_stock')
        ->and($item['sale_price'])->toBe('1200.00 INR');

    // The product page tells Google the same: out of stock at that price
    $page = $this->get(route('product.show', ['slug' => $product->slug, 'upid' => $variant->upid]))->assertOk()->getContent();
    expect($page)->toContain('"availability":"https://schema.org/OutOfStock"')->toContain('"price":"1200.00"');

    // Resumed: back in stock, and the pause date is gone
    app(SellerListingPauseService::class)->resume($listing->sellerProfile, $product);
    Cache::forget(GoogleShoppingFeed::CACHE_KEY);
    expect(feedItems()[$variant->upid]['availability'])->toBe('in_stock')
        ->and($listing->fresh()->paused_at)->toBeNull();
});

test('a product paused for more than 30 days, or switched off by an admin or import, is left out', function () {
    $paused = feedProduct(['title' => 'Old Pause Lamp']);
    $pausedListing = $paused->variants->first()->listings()->first();
    $pausedListing->update(['status' => ListingStatus::Inactive, 'paused_at' => now()->subDays(Listing::PAUSED_FEED_DAYS + 1)]);

    $held = feedProduct(['title' => 'Held Back Lamp']);
    $held->variants->first()->listings()->first()->update(['status' => ListingStatus::Inactive]);

    $items = feedItems();
    expect($items)->not->toHaveKey($paused->variants->first()->upid)
        ->and($items)->not->toHaveKey($held->variants->first()->upid);
});

test('setting an offer to Inactive on the edit page is a pause; saving it again keeps the first date', function () {
    $product = feedProduct();
    $listing = $product->variants->first()->listings()->first();

    Listing::createOrRestore([...$listing->only(['seller_profile_id', 'product_variant_id', 'sku', 'mrp', 'selling_price', 'stock']), 'status' => ListingStatus::Inactive, 'paused_at' => now()->subDays(5)]);
    $first = $listing->fresh()->paused_at;

    Listing::createOrRestore([...$listing->only(['seller_profile_id', 'product_variant_id', 'sku', 'mrp', 'selling_price', 'stock']), 'status' => ListingStatus::Inactive, 'paused_at' => now()]);

    expect($first)->not->toBeNull()
        ->and($listing->fresh()->paused_at->toDateTimeString())->toBe($first->toDateTimeString());

    // Any other status clears it
    $listing->fresh()->update(['status' => ListingStatus::Active]);
    expect($listing->fresh()->paused_at)->toBeNull();
});

test('lamps, plug-in night lamps and toys get Google\'s own category; other products are left for Google', function () {
    $lamp = feedProduct(['title' => 'Ganesha Acrylic Table Lamp']);
    $plugIn = feedProduct(['title' => 'Krishna Plug-in 3D Night Lamp']);
    $box = feedProduct(['title' => 'Bal Krishna Wooden Box Light', 'category' => 'Decor', 'vertical' => 'Wall Art']);
    $toy = feedProduct(['title' => 'Stacking Rings', 'category' => 'Toys', 'vertical' => 'Baby Toys']);
    $sticker = feedProduct(['title' => 'Om Mirror Wall Sticker', 'category' => 'Decor', 'vertical' => 'Wall Art']);

    $items = feedItems();
    expect($items[$lamp->variants->first()->upid]['google_product_category'])->toBe('Home & Garden > Lighting > Lamps')
        ->and($items[$plugIn->variants->first()->upid]['google_product_category'])->toBe('Home & Garden > Lighting > Night Lights & Ambient Lighting')
        ->and($items[$box->variants->first()->upid]['google_product_category'])->toBe('Home & Garden > Lighting > Lamps')
        ->and($items[$toy->variants->first()->upid]['google_product_category'])->toBe('Toys & Games > Toys')
        ->and($items[$sticker->variants->first()->upid])->not->toHaveKey('google_product_category');
});

test('a short description gets the product\'s own highlights added, without repeating any', function () {
    $product = feedProduct();
    $product->update([
        'description' => 'A soft glow for bedtime.',
        'highlights' => ['Warm white light', 'A soft glow for bedtime', 'Size: 16 cm'],
    ]);

    expect(feedItems()[$product->variants->first()->upid]['description'])
        ->toBe('A soft glow for bedtime. Warm white light. Size: 16 cm.');

    Cache::forget(GoogleShoppingFeed::CACHE_KEY);
    $long = str_repeat('Made with care in clear acrylic on a wooden base. ', 4);
    $product->update(['description' => $long]);
    expect(feedItems()[$product->variants->first()->upid]['description'])->toBe(trim($long));
});
