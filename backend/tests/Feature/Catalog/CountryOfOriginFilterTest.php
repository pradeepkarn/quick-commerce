<?php

use App\Catalog\Models\SellerProductDeclaration;
use App\Catalog\Services\DeclarationService;
use App\Enums\ListingStatus;
use App\Enums\SellerStatus;
use App\Models\Listing;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\Vertical;
use App\Search\Contracts\SearchIndexerInterface;
use App\Search\Services\ProductDocumentBuilder;
use Livewire\Livewire;

function productFrom(string $title, ?string $country, array $options = []): Product
{
    $product = makeSearchableProduct(['title' => $title, ...$options]);

    if ($country) {
        SellerProductDeclaration::factory()->create([
            'seller_profile_id' => $product->listings()->first()->seller_profile_id,
            'product_id' => $product->id,
            'country_of_origin' => $country,
        ]);
    }

    return $product->fresh();
}

function catalogPage(array $query = [])
{
    return Livewire::withQueryParams($query)->test('pages::storefront.product-index');
}

test('the filter narrows products to a country, and several countries widen it', function () {
    productFrom('Indian Wooden Train', 'IN');
    productFrom('Chinese Robot', 'CN');
    productFrom('Vietnamese Doll', 'VN');
    productFrom('Undeclared Kite', null);

    catalogPage()
        ->assertSee('Undeclared Kite')
        ->set('countries', ['CN'])
        ->assertSee('Chinese Robot')
        ->assertDontSee('Indian Wooden Train')
        ->assertDontSee('Undeclared Kite')
        ->set('countries', ['CN', 'VN'])
        ->assertSee('Chinese Robot')
        ->assertSee('Vietnamese Doll')
        ->assertDontSee('Indian Wooden Train');
});

test('countries come with counts, and picking one does not empty the others', function () {
    productFrom('Indian Wooden Train', 'IN');
    productFrom('Indian Puzzle', 'IN');
    productFrom('Chinese Robot', 'CN');

    $counts = fn ($page) => collect($page->instance()->availableCountries)->pluck('count', 'name')->all();

    expect($counts(catalogPage()))->toBe(['China' => 1, 'India' => 2])
        ->and($counts(catalogPage(['countries' => ['CN']])))->toBe(['China' => 1, 'India' => 2]);
});

test('the list can be sorted by most products as well as by name', function () {
    productFrom('Chinese Robot', 'CN');
    productFrom('Indian Wooden Train', 'IN');
    productFrom('Indian Puzzle', 'IN');

    $rows = catalogPage()->instance()->availableCountries;

    expect(array_column($rows, 'name'))->toBe(['China', 'India'])
        ->and(array_column($rows, 'rank'))->toBe([1, 0]);
});

test('counts follow the other filters and the search', function () {
    productFrom('Wooden Train', 'IN', ['brand' => 'Asha']);
    productFrom('Wooden Robot', 'CN', ['brand' => 'Bolt']);
    productFrom('Plastic Robot', 'VN', ['brand' => 'Bolt']);
    app(SearchIndexerInterface::class)->rebuild();

    $names = fn ($page) => array_column($page->instance()->availableCountries, 'name');

    expect($names(catalogPage(['brands' => ['bolt']])))->toBe(['China', 'Vietnam'])
        ->and($names(catalogPage(['q' => 'wooden'])))->toBe(['China', 'India']);

    catalogPage(['q' => 'wooden', 'countries' => ['CN']])
        ->assertSee('Wooden Robot')
        ->assertDontSee('Wooden Train')
        ->assertDontSee('Plastic Robot');
});

test('a product sold from two countries shows under both', function () {
    $product = productFrom('Wooden Train', 'IN');
    $other = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    Listing::factory()->create([
        'product_variant_id' => $product->listings()->first()->product_variant_id,
        'seller_profile_id' => $other->id,
        'status' => ListingStatus::Active,
    ]);
    SellerProductDeclaration::factory()->create(['seller_profile_id' => $other->id, 'product_id' => $product->id, 'country_of_origin' => 'CN']);

    catalogPage()->set('countries', ['IN'])->assertSee('Wooden Train');
    catalogPage()->set('countries', ['CN'])->assertSee('Wooden Train');
});

test('a seller who stopped selling a product no longer counts for its country', function () {
    $product = productFrom('Wooden Train', 'CN');

    expect(array_column(catalogPage()->instance()->availableCountries, 'code'))->toBe(['CN']);

    $product->listings()->first()->update(['status' => ListingStatus::Inactive]);

    expect(catalogPage()->instance()->availableCountries)->toBe([]);
});

test('a suspended seller, or one short of a BIS licence once it is enforced, does not count', function () {
    $product = productFrom('Stacking Rings', 'IN');
    $seller = SellerProfile::find($product->listings()->first()->seller_profile_id);

    Vertical::whereKey($product->vertical_id)->update(['requires_bis' => true]);
    config(['catalog.declarations_required_from' => now()->subDay()->toDateString()]);
    expect(SellerProductDeclaration::query()->onSale()->exists())->toBeFalse();

    SellerProductDeclaration::sole()->update(['bis_licence' => 'CM/L-1234567']);
    expect(SellerProductDeclaration::query()->onSale()->exists())->toBeTrue();

    $seller->update(['status' => SellerStatus::Suspended]);
    expect(SellerProductDeclaration::query()->onSale()->exists())->toBeFalse();
});

test('the filter section is hidden until a product has a declared country', function () {
    productFrom('Undeclared Kite', null);

    catalogPage()->assertDontSee('data-test="country-filter"', false);

    productFrom('Chinese Robot', 'CN');

    catalogPage()->assertSee('data-test="country-filter"', false);
});

test('junk in the URL is ignored, and lower-case codes work', function () {
    productFrom('Chinese Robot', 'CN');
    productFrom('Indian Wooden Train', 'IN');

    $page = catalogPage(['countries' => ['cn', 'XX', "' OR 1=1"]]);

    expect($page->instance()->selectedCountries)->toBe(['CN']);
    $page->assertSee('Chinese Robot')->assertDontSee('Indian Wooden Train');
});

test('a picked country stays listed, so it can be unticked, and its chip clears it', function () {
    productFrom('Indian Wooden Train', 'IN', ['brand' => 'Asha']);
    productFrom('Chinese Robot', 'CN', ['brand' => 'Bolt']);

    $page = catalogPage(['countries' => ['CN'], 'brands' => ['asha']]);

    expect(collect($page->instance()->availableCountries)->pluck('count', 'name')->all())->toBe(['China' => 0, 'India' => 1]);

    $page->assertSee('Country of origin: China')
        ->call('clearFilter', 'country', 'CN')
        ->assertSet('countries', [])
        ->assertSee('Indian Wooden Train');
});

test('reset clears the countries, and the mobile sheet previews and applies them', function () {
    productFrom('Chinese Robot', 'CN');
    productFrom('Indian Wooden Train', 'IN');

    $page = catalogPage()->set('countries', ['CN'])->call('resetFilters')->assertSet('countries', []);

    $draft = ['countries' => ['IN']];
    $preview = $page->instance()->previewFilters($draft);
    expect($preview['count'])->toBe(1)
        ->and(array_column($preview['countries'], 'name'))->toBe(['China', 'India']);

    $page->call('applyFilters', $draft)
        ->assertSet('countries', ['IN'])
        ->assertSee('Indian Wooden Train')
        ->assertDontSee('Chinese Robot');
});

test('search documents carry the countries of current sellers', function () {
    $product = productFrom('Wooden Train', 'IN');
    $other = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $otherListing = Listing::factory()->create([
        'product_variant_id' => $product->listings()->first()->product_variant_id,
        'seller_profile_id' => $other->id,
        'status' => ListingStatus::Active,
    ]);
    SellerProductDeclaration::factory()->create(['seller_profile_id' => $other->id, 'product_id' => $product->id, 'country_of_origin' => 'CN']);

    $countries = fn () => app(ProductDocumentBuilder::class)->buildMany([$product->id])[$product->id]['origin_countries'];

    expect($countries())->toEqualCanonicalizing(['IN', 'CN']);

    $otherListing->update(['status' => ListingStatus::Inactive]);

    expect($countries())->toBe(['IN']);
});

test('saving a declaration queues the product for reindexing', function () {
    $product = productFrom('Wooden Train', null);
    $seller = SellerProfile::find($product->listings()->first()->seller_profile_id);

    $indexer = Mockery::spy(SearchIndexerInterface::class);
    app()->instance(SearchIndexerInterface::class, $indexer);

    app(DeclarationService::class)->save($seller, $product, validDeclaration());

    $indexer->shouldHaveReceived('queue')->with($product->id);
});
