<?php

use App\Catalog\Models\SellerProductDeclaration;
use App\Catalog\Services\DeclarationService;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Models\Admin;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Services\CartService;
use App\Services\ProductBuyBoxService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function declaringSeller(): User
{
    $user = User::factory()->create();
    SellerProfile::factory()->create([
        'user_id' => $user->id,
        'status' => SellerStatus::Approved,
        'legal_name' => 'Asha Toys LLP',
        'store_name' => 'Asha Toys',
        'pickup_address_line1' => '12 Market Road',
        'pickup_address_line2' => null,
        'pickup_city' => 'Pune',
        'pickup_state' => 'Maharashtra',
        'pickup_postal_code' => '411001',
    ]);

    return $user;
}

/**
 * An approved product with one live offer from this seller.
 */
function liveProductOf(User $user, array $attributes = []): Product
{
    $product = Product::factory()->approved()->create(['created_by' => $user->sellerProfile->id, ...$attributes]);
    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'variant_attributes' => []]);
    Listing::factory()->create(['product_variant_id' => $variant->id, 'seller_profile_id' => $user->sellerProfile->id, 'status' => ListingStatus::Active, 'stock' => 10]);

    return $product->fresh();
}

function enforceDeclarations(): void
{
    config(['catalog.declarations_required_from' => now()->subDay()->toDateString()]);
}

test('a declaration needs the country, manufacturer and consumer care, and the seller confirming it', function () {
    $user = declaringSeller();
    $product = liveProductOf($user);
    $service = app(DeclarationService::class);

    try {
        $service->save($user->sellerProfile, $product, ['country_of_origin' => 'XX']);
        $this->fail('Should not save');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toContain(
            'declaration.country_of_origin',
            'declaration.manufacturer_name',
            'declaration.manufacturer_address',
            'declaration.consumer_care',
            'declaration.confirmed',
        );
    }

    $service->save($user->sellerProfile, $product, validDeclaration());

    expect(SellerProductDeclaration::sole()->declared_at)->not->toBeNull()
        ->and($service->isComplete($user->sellerProfile, $product))->toBeTrue();
});

test('imported goods need an importer, and the importer is cleared for goods made in India', function () {
    $user = declaringSeller();
    $product = liveProductOf($user);
    $service = app(DeclarationService::class);

    expect(fn () => $service->save($user->sellerProfile, $product, validDeclaration(['country_of_origin' => 'CN'])))
        ->toThrow(ValidationException::class, 'importer name');

    $service->save($user->sellerProfile, $product, validDeclaration([
        'country_of_origin' => 'CN', 'importer_name' => 'Asha Imports', 'importer_address' => '12 Market Road, Pune 411001',
    ]));
    expect(SellerProductDeclaration::sole()->importer_name)->toBe('Asha Imports');

    $service->save($user->sellerProfile, $product, validDeclaration([
        'country_of_origin' => 'IN', 'importer_name' => 'Asha Imports', 'importer_address' => '12 Market Road, Pune 411001',
    ]));
    expect(SellerProductDeclaration::sole()->importer_name)->toBeNull();
});

test('a packer is needed only when someone else packs it', function () {
    $user = declaringSeller();
    $product = liveProductOf($user);
    $service = app(DeclarationService::class);

    expect(fn () => $service->save($user->sellerProfile, $product, validDeclaration(['has_packer' => true])))
        ->toThrow(ValidationException::class, 'packer name');

    $service->save($user->sellerProfile, $product, validDeclaration(['packer_name' => 'Left Over Ltd', 'packer_address' => 'Should not be stored at all']));
    expect(SellerProductDeclaration::sole()->packer_name)->toBeNull();
});

test('two sellers of the same product declare separately', function () {
    $first = declaringSeller();
    $second = declaringSeller();
    $product = liveProductOf($first);
    $service = app(DeclarationService::class);

    $service->save($first->sellerProfile, $product, validDeclaration());

    expect($service->isComplete($first->sellerProfile, $product))->toBeTrue()
        ->and($service->isComplete($second->sellerProfile, $product))->toBeFalse();
});

test('a category that needs BIS needs the licence number, even for sellers who declared before it was switched on', function () {
    $user = declaringSeller();
    $product = liveProductOf($user);
    $service = app(DeclarationService::class);
    $service->save($user->sellerProfile, $product, validDeclaration());

    Vertical::whereKey($product->vertical_id)->update(['requires_bis' => true]);
    $product = $product->fresh();

    expect($service->isComplete($user->sellerProfile, $product))->toBeFalse()
        ->and(fn () => $service->save($user->sellerProfile, $product, validDeclaration()))->toThrow(ValidationException::class, 'BIS licence number');

    $service->save($user->sellerProfile, $product, validDeclaration(['bis_licence' => 'CM/L-1234567']));

    expect($service->isComplete($user->sellerProfile, $product))->toBeTrue();
});

test('admin switches BIS on for a category', function () {
    $vertical = Product::factory()->create()->vertical;

    Livewire::actingAs(Admin::factory()->superAdmin()->create(), 'admin')
        ->test('pages::admin.catalog.verticals')
        ->call('openEditModal', $vertical->id)
        ->set('requires_bis', true)
        ->call('saveVertical')
        ->assertHasNoErrors()
        ->assertSee('BIS licence required');

    expect($vertical->fresh()->requires_bis)->toBeTrue();
});

test('quick sell asks for the declaration and fills in an earlier one', function () {
    $user = declaringSeller();
    $product = liveProductOf(declaringSeller());
    $variant = $product->variants()->first();

    $listIt = fn () => Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->call('openQuickSellModal', $variant->id)
        ->set('quick_sku', 'ASHA-1')
        ->set('quick_mrp', '999')
        ->set('quick_price', '799')
        ->set('quick_stock', '5');

    $listIt()->call('submitQuickSell')->assertHasErrors('declaration.manufacturer_name');
    expect(Listing::where('seller_profile_id', $user->sellerProfile->id)->exists())->toBeFalse();

    $listIt()->set('declaration', validDeclaration())->call('submitQuickSell')->assertHasNoErrors()->assertRedirect();

    expect(Listing::where('seller_profile_id', $user->sellerProfile->id)->count())->toBe(1);
    $listIt()->assertSet('declaration.manufacturer_name', 'Toy Works Pvt Ltd')->assertSet('declaration.confirmed', false);
});

test('"Use my business details" fills the manufacturer or packer', function () {
    $user = declaringSeller();
    $product = liveProductOf($user);

    Livewire::actingAs($user)
        ->test('pages::seller.products-edit', ['product' => $product])
        ->call('useBusinessDetails', 'manufacturer')
        ->assertSet('declaration.manufacturer_name', 'Asha Toys LLP')
        ->assertSet('declaration.manufacturer_address', '12 Market Road, Pune, Maharashtra, 411001')
        ->call('useBusinessDetails', 'packer')
        ->assertSet('declaration.packer_name', 'Asha Toys LLP');
});

test('the edit page saves a declaration at once, without QC, and needs one for active offers', function () {
    $user = declaringSeller();
    $product = liveProductOf($user);

    $page = Livewire::actingAs($user)
        ->test('pages::seller.products-edit', ['product' => $product])
        ->assertSee('Your declarations for this product')
        ->call('saveListingOffers')
        ->assertHasErrors('general');

    $page->set('declaration', validDeclaration())
        ->call('saveDeclarationCard')
        ->assertHasNoErrors()
        ->assertSet('declaration.confirmed', false)
        ->call('saveListingOffers')
        ->assertHasNoErrors();

    expect($product->fresh()->qc_status)->toBe(ProductQcStatus::Approved);
});

test('a seller can pause all their offers without a declaration', function () {
    $user = declaringSeller();
    $service = app(DeclarationService::class);

    expect($service->anyActive([['status' => 'inactive'], ['status' => 'draft']]))->toBeFalse()
        ->and($service->anyActive([['status' => 'inactive'], ['status' => 'active']]))->toBeTrue()
        ->and($service->anyActive([['status' => ListingStatus::Active]]))->toBeTrue();
});

test('quick stock can always lower stock, but adding stock needs a declaration', function () {
    $user = declaringSeller();
    $product = liveProductOf($user);
    $listing = Listing::sole();

    $modal = Livewire::actingAs($user)
        ->test('pages::seller.products-index')
        ->call('openStockModal', $product->id);

    $modal->set("stockData.{$listing->id}.current", 25)
        ->call('saveStock')
        ->assertHasErrors("stockData.{$listing->id}.current");
    expect($listing->fresh()->stock)->toBe(10);

    $modal->set("stockData.{$listing->id}.current", 0)
        ->call('saveStock')
        ->assertHasNoErrors();
    expect($listing->fresh()->stock)->toBe(0);
});

test('My Products shows which live products need declaring', function () {
    $user = declaringSeller();
    $missing = liveProductOf($user, ['title' => 'Undeclared Wooden Train']);
    $declared = liveProductOf($user, ['title' => 'Declared Wooden Puzzle']);
    SellerProductDeclaration::factory()->create(['seller_profile_id' => $user->sellerProfile->id, 'product_id' => $declared->id]);
    config(['catalog.declarations_required_from' => '2027-03-01']);

    Livewire::actingAs($user)
        ->test('pages::seller.products-index')
        ->assertSee('1 product need your declarations')
        ->assertSee('From 1 Mar 2027')
        ->assertSee('Declarations missing')
        ->set('status_filter', 'declarations_missing')
        ->assertSee('Undeclared Wooden Train')
        ->assertDontSee('Declared Wooden Puzzle');

    expect(Product::query()->missingDeclarationBy($user->sellerProfile->id)->pluck('products.id')->all())->toBe([$missing->id]);
});

test('admin QC shows what each seller declared', function () {
    $user = declaringSeller();
    $product = liveProductOf($user);
    SellerProductDeclaration::factory()->create(['seller_profile_id' => $user->sellerProfile->id, 'product_id' => $product->id, 'country_of_origin' => 'VN', 'importer_name' => 'Asha Imports']);

    Livewire::actingAs(Admin::factory()->superAdmin()->create(), 'admin')
        ->test('pages::admin.catalog.products')
        ->call('openReviewModal', $product->id)
        ->assertSee('Seller Declarations')
        ->assertSee('Vietnam')
        ->assertSee('Asha Imports');
});

test('before the date, undeclared listings keep selling; a blank date never stops them', function () {
    $user = declaringSeller();
    $listing = liveProductOf($user)->listings()->first();

    config(['catalog.declarations_required_from' => null]);
    expect(app(DeclarationService::class)->enforced())->toBeFalse()->and($listing->meetsDeclarationRule())->toBeTrue();

    config(['catalog.declarations_required_from' => now()->addDays(5)->toDateString()]);
    expect(app(DeclarationService::class)->enforced())->toBeFalse()->and($listing->meetsDeclarationRule())->toBeTrue();
});

test('after the date, an undeclared listing drops out of the buy box and cannot be bought', function () {
    $product = makeSearchableProduct(['title' => 'Wooden Train']);
    $listing = $product->fresh()->listings()->first();
    $seller = SellerProfile::find($listing->seller_profile_id);
    expect($product->fresh()->buy_box_listing_id)->toBe($listing->id);

    enforceDeclarations();
    app(ProductBuyBoxService::class)->refresh($product);

    expect($product->fresh()->buy_box_listing_id)->toBeNull()
        ->and($listing->isPubliclyVisible())->toBeFalse();

    $added = app(CartService::class)->add($listing->id);
    expect($added['success'])->toBeFalse();

    // Declaring brings it straight back, with no wait for the nightly refresh
    app(DeclarationService::class)->save($seller, $product->fresh(), validDeclaration());

    expect($product->fresh()->buy_box_listing_id)->toBe($listing->id)
        ->and($listing->meetsDeclarationRule())->toBeTrue();
});

test('after the date, the BIS licence counts too', function () {
    $product = makeSearchableProduct(['title' => 'Stacking Rings']);
    $listing = $product->fresh()->listings()->first();
    SellerProductDeclaration::factory()->create(['seller_profile_id' => $listing->seller_profile_id, 'product_id' => $product->id]);
    Vertical::whereKey($product->vertical_id)->update(['requires_bis' => true]);

    enforceDeclarations();
    expect($listing->meetsDeclarationRule())->toBeFalse();

    SellerProductDeclaration::sole()->update(['bis_licence' => 'CM/L-1234567']);
    expect($listing->meetsDeclarationRule())->toBeTrue();
});

test('starting a new product does not carry over the last draft\'s details', function () {
    $user = declaringSeller();
    $draft = Product::factory()->draft()->create([
        'created_by' => $user->sellerProfile->id,
        'personalisation' => ['fields' => [['key' => 'names', 'label' => 'Names', 'type' => 'text', 'required' => true]]],
    ]);
    SellerProductDeclaration::factory()->create(['seller_profile_id' => $user->sellerProfile->id, 'product_id' => $draft->id]);

    Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->assertSet('madeToOrder', true)
        ->assertSet('declaration.manufacturer_name', 'Toy Works Pvt Ltd')
        ->call('startNewProduct')
        ->assertSet('madeToOrder', false)
        ->assertSet('personalisationFields', [])
        ->assertSet('declaration.manufacturer_name', '');
});

test('consumer care never carries a placeholder email: the autofill uses the real one, and saving one is refused', function () {
    $user = declaringSeller();
    $user->forceFill(['email' => 'shop@ashatoys.example'])->save();
    $user->sellerProfile->forceFill(['support_email' => 'asha@seller.invalid', 'support_phone' => '9876501234'])->save();
    $product = liveProductOf($user);
    $service = app(DeclarationService::class);

    // Saving a placeholder email is refused with a plain message
    try {
        $service->save($user->sellerProfile, $product, [...validDeclaration(), 'consumer_care' => 'Phone: 9876501234, Email: asha@seller.invalid']);
        $this->fail('Should not save');
    } catch (ValidationException $e) {
        expect($e->errors()['declaration.consumer_care'][0])->toContain('placeholder');
    }

    // An earlier product saved with the placeholder (before this rule) is not copied: the real email is filled in
    SellerProductDeclaration::create([
        'seller_profile_id' => $user->sellerProfile->id, 'product_id' => $product->id, 'country_of_origin' => 'IN',
        'manufacturer_name' => 'Toy Works Pvt Ltd', 'manufacturer_address' => '12 Market Road, Pune 411001',
        'consumer_care' => 'Phone: 9876501234, Email: asha@seller.invalid', 'declared_at' => now(),
    ]);
    Livewire::actingAs($user)->test('pages::seller.products-create')->call('startNewProduct')
        ->assertSet('declaration.consumer_care', 'Phone: 9876501234, Email: shop@ashatoys.example')
        ->assertSet('declaration.manufacturer_name', 'Toy Works Pvt Ltd');

    expect(DeclarationService::isPlaceholderEmail('Email: shop@giftkidukan.com'))->toBeFalse()
        ->and(DeclarationService::isPlaceholderEmail('Email: giftkidukan@seller.invalid'))->toBeTrue();
});
