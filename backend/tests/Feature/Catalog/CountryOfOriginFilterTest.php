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
