<?php

use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\VariantQcStatus;
use App\Models\Category;
use App\Models\SellerProfile;
use App\Stores\Enums\StoreStaffRole;

// Ready catalogue T1 (docs/prompts/catalogue-templates.md in the Sprynt root): a store finds approved catalogue
// products without a barcode, by name, brand or category, and sees which ones it already sells.

beforeEach(function () {
    $this->merchant = SellerProfile::factory()->approved()->create();
    $this->store = testStore($this->merchant->id);
    $this->owner = staffToken($this->merchant->user);

    // The shared catalogue, built by another merchant
    $other = SellerProfile::factory()->approved()->create();
    $this->lays = makeSearchableProduct(['title' => 'Classic Salted Potato Chips 52 g', 'brand' => "Lay's", 'category' => 'Snacks', 'vertical' => 'Chips'], $other);
    $this->kurkure = makeSearchableProduct(['title' => 'Masala Munch 75 g', 'brand' => 'Kurkure', 'category' => 'Snacks', 'vertical' => 'Chips'], $other);
    $this->butter = makeSearchableProduct(['title' => 'Pasteurised Butter 100 g', 'brand' => 'Amul', 'category' => 'Dairy', 'vertical' => 'Butter'], $other);
    $this->butter->variants()->firstOrFail()->update(['barcode' => '8901262010016']);
});

test('the catalogue lists approved products with brand, size and a starting MRP', function () {
    $res = $this->withToken($this->owner)->getJson('/api/v1/seller/catalogue')->assertOk();

    expect(collect($res->json('data'))->pluck('title')->all())
        ->toContain('Classic Salted Potato Chips 52 g', 'Masala Munch 75 g', 'Pasteurised Butter 100 g');

    $chips = collect($res->json('data'))->firstWhere('title', 'Classic Salted Potato Chips 52 g');
    expect($chips['brand']['name'])->toBe("Lay's")
        ->and($chips['categoryName'])->toBe('Snacks')
        ->and($chips['inStore'])->toBeFalse()
        ->and($chips['listingId'])->toBeNull()
        ->and($chips['mrpHint'])->toBeInt();
});

test('search matches every word in the name or brand, or the start of a barcode', function () {
    $titles = fn (string $q) => collect($this->withToken($this->owner)->getJson('/api/v1/seller/catalogue?q='.urlencode($q))->assertOk()->json('data'))->pluck('title')->all();

    expect($titles('lay salted'))->toBe(['Classic Salted Potato Chips 52 g'])
        ->and($titles('amul'))->toBe(['Pasteurised Butter 100 g'])
        ->and($titles('masala'))->toBe(['Masala Munch 75 g'])
        ->and($titles('89012620'))->toBe(['Pasteurised Butter 100 g'])
        ->and($titles('lay butter'))->toBe([]);
});

test('brand and category chips come with counts and filter the list', function () {
    $res = $this->withToken($this->owner)->getJson('/api/v1/seller/catalogue')->assertOk();
    $categories = collect($res->json('facets.categories'))->pluck('count', 'name');
    expect($categories['Snacks'])->toBe(2)->and($categories['Dairy'])->toBe(1)
        ->and(collect($res->json('facets.brands'))->pluck('name')->all())->toContain("Lay's", 'Kurkure', 'Amul');

    $snacks = Category::where('slug', 'snacks')->value('id');
    $onlySnacks = $this->getJson("/api/v1/seller/catalogue?categoryId={$snacks}")->assertOk()->json('data');
    expect(collect($onlySnacks)->pluck('title')->sort()->values()->all())->toBe(['Classic Salted Potato Chips 52 g', 'Masala Munch 75 g']);

    $brand = $this->kurkure->brand_id;
    expect(collect($this->getJson("/api/v1/seller/catalogue?brandId={$brand}")->assertOk()->json('data'))->pluck('title')->all())->toBe(['Masala Munch 75 g']);

    // A sub-category's products count under its top category
    $sub = Category::create(['name' => 'Namkeen', 'slug' => 'namkeen', 'parent_id' => $snacks]);
    $this->kurkure->vertical->update(['category_id' => $sub->id]);
    expect(collect($this->getJson("/api/v1/seller/catalogue?categoryId={$snacks}")->json('data'))->pluck('title'))->toContain('Masala Munch 75 g');
});

test('products waiting for QC or with an unapproved size stay out of the catalogue', function () {
    $this->kurkure->update(['qc_status' => ProductQcStatus::QcPending]);
    $this->lays->variants()->update(['qc_status' => VariantQcStatus::QcPending]);

    $titles = collect($this->withToken($this->owner)->getJson('/api/v1/seller/catalogue')->assertOk()->json('data'))->pluck('title')->all();
    expect($titles)->toBe(['Pasteurised Butter 100 g']);
});

test('a product the store already sells is marked, and adding it from the catalogue works', function () {
    $variant = $this->lays->variants()->firstOrFail();
    $this->withToken($this->owner)->postJson('/api/v1/seller/listings', ['variantId' => (string) $variant->id, 'mrp' => 2000, 'price' => 1900, 'stock' => 10])
        ->assertCreated();

    $chips = collect($this->getJson('/api/v1/seller/catalogue?q=lay')->assertOk()->json('data'))->first();
    expect($chips['inStore'])->toBeTrue()->and($chips['listingId'])->not->toBeNull();

    // Another store of a different merchant still sees it as not listed
    $rival = SellerProfile::factory()->approved()->create();
    testStore($rival->id);
    $theirs = collect($this->withToken(staffToken($rival->user))->getJson('/api/v1/seller/catalogue?q=lay')->assertOk()->json('data'))->first();
    expect($theirs['inStore'])->toBeFalse();

    $this->assertDatabaseHas('listings', ['store_id' => $this->store->id, 'product_variant_id' => $variant->id, 'status' => ListingStatus::Active->value]);
});

test('pages load more with a cursor, and only the first page carries the counts', function () {
    $other = SellerProfile::factory()->approved()->create();
    foreach (range(1, 25) as $n) {
        makeSearchableProduct(['title' => "Sample Biscuit {$n}", 'brand' => 'Parle', 'category' => 'Snacks', 'vertical' => 'Biscuits'], $other);
    }

    $first = $this->withToken($this->owner)->getJson('/api/v1/seller/catalogue')->assertOk();
    expect($first->json('data'))->toHaveCount(24)->and($first->json('facets'))->not->toBeNull();

    $second = $this->getJson('/api/v1/seller/catalogue?cursor='.urlencode((string) $first->json('nextCursor')))->assertOk();
    expect($second->json('data'))->toHaveCount(4)->and($second->json('facets'))->toBeNull()->and($second->json('nextCursor'))->toBeNull();
});

test('only staff who manage the catalogue can browse it', function () {
    $picker = staffMember($this->store, StoreStaffRole::Picker);
    $this->withToken(staffToken($picker))->getJson('/api/v1/seller/catalogue')->assertForbidden();
    $this->withToken('nope')->getJson('/api/v1/seller/catalogue')->assertUnauthorized();
});
