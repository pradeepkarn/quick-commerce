<?php

use App\Catalog\Models\SellerProductDeclaration;
use App\Enums\FoodMark;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Models\Listing;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Models\VerticalAttribute;
use Database\Seeders\StarterProductTypesSeeder;
use Livewire\Livewire;

/*
| Product form P1 (docs/prompts/product-form.md in the Sprynt root): the data a form for any product type needs.
| Food mark, net quantity per size, max per order, FSSAI on food types, and fields grouped under headings.
*/

test('a product carries its food mark, and only the green mark counts as veg', function () {
    $product = makeSearchableProduct(['title' => 'Toned Milk']);
    $product->update(['food_mark' => FoodMark::Veg]);

    expect($product->fresh()->food_mark)->toBe(FoodMark::Veg)
        ->and(FoodMark::Veg->isVeg())->toBeTrue()
        ->and(FoodMark::Egg->isVeg())->toBeFalse()
        ->and(FoodMark::Egg->label())->toBe('Contains egg');

    $toy = makeSearchableProduct(['title' => 'Stacking Rings']);
    expect($toy->fresh()->food_mark)->toBeNull();
});

test('each size has its own net quantity, and a one-size product falls back to the product\'s', function () {
    $product = makeSearchableProduct(['title' => 'Whole Wheat Atta']);
    $product->update(['net_quantity' => '5', 'net_quantity_unit' => NetQuantityUnit::Kilogram]);
    $variant = $product->variants()->first();

    expect($variant->netQuantityLabel())->toBe('5 kg');

    $variant->update(['net_quantity' => '500', 'net_quantity_unit' => NetQuantityUnit::Gram]);
    expect($variant->fresh()->netQuantityLabel())->toBe('500 g')
        ->and(NetQuantityUnit::format('1', NetQuantityUnit::Pack))->toBe('1 pack')
        ->and(NetQuantityUnit::format('3', NetQuantityUnit::Pack))->toBe('3 packs')
        ->and(NetQuantityUnit::unitSalePrice(12000, '2', NetQuantityUnit::Pack))->toBe('₹60.00 per pack');
});

test('max per order is the listing\'s own limit, else the store default, and never more than the stock', function () {
    config(['catalog.max_per_order_default' => 8]);
    $listing = makeSearchableProduct(['title' => 'Banana'])->variants()->first()->listings()->first();

    $listing->update(['stock' => 50, 'max_per_order' => null]);
    expect($listing->fresh()->maxPerOrder())->toBe(8);

    $listing->update(['max_per_order' => 3]);
    expect($listing->fresh()->maxPerOrder())->toBe(3);

    $listing->update(['max_per_order' => null, 'stock' => 2]);
    expect($listing->fresh()->maxPerOrder())->toBe(2);

    $listing->update(['stock' => 0]);
    expect($listing->fresh()->maxPerOrder())->toBe(0);
});

test('the starter product types mark food as needing FSSAI and toys as needing BIS, with grouped fields', function () {
    $this->seed(StarterProductTypesSeeder::class);

    $atta = Vertical::where('slug', 'atta-flours')->sole();
    $toys = Vertical::where('slug', 'learning-toys')->sole();
    $lamps = Vertical::where('slug', 'lamps-night-lights')->sole();

    expect($atta->requires_fssai)->toBeTrue()->and($atta->requires_bis)->toBeFalse()
        ->and($toys->requires_fssai)->toBeFalse()->and($toys->requires_bis)->toBeTrue()
        ->and($lamps->requires_fssai)->toBeFalse()->and($lamps->requires_bis)->toBeFalse();

    $shelfLife = VerticalAttribute::where('vertical_id', $atta->id)->where('code', 'shelf_life')->sole();
    expect($shelfLife->group)->toBe('Food information')
        ->and($shelfLife->is_required)->toBeTrue()
        ->and($shelfLife->help)->toContain('As printed on the pack');

    $age = VerticalAttribute::where('vertical_id', $toys->id)->where('code', 'age_group')->sole();
    expect($age->group)->toBe('About the product')
        ->and(collect($age->options)->pluck('label')->all())->toContain('3–5 years');

    // Food fields never show on a toy, and toy fields never on food
    expect(VerticalAttribute::where('vertical_id', $toys->id)->where('group', 'Food information')->exists())->toBeFalse()
        ->and(VerticalAttribute::where('vertical_id', $atta->id)->where('code', 'age_group')->exists())->toBeFalse();
});

test('running the starter types again adds nothing and keeps what admin changed', function () {
    $this->seed(StarterProductTypesSeeder::class);
    $types = Vertical::count();
    $fields = VerticalAttribute::count();

    $atta = Vertical::where('slug', 'atta-flours')->sole();
    $atta->update(['gst_rate' => 12]);
    VerticalAttribute::where('vertical_id', $atta->id)->where('code', 'allergens')->update(['help' => 'Admin wrote this']);

    $this->seed(StarterProductTypesSeeder::class);

    expect(Vertical::count())->toBe($types)
        ->and(VerticalAttribute::count())->toBe($fields)
        ->and($atta->fresh()->gst_rate)->toBe(12.0)
        ->and(VerticalAttribute::where('vertical_id', $atta->id)->where('code', 'allergens')->value('help'))->toBe('Admin wrote this');
});

test('a seller\'s declaration keeps the FSSAI licence', function () {
    $product = makeSearchableProduct(['title' => 'Basmati Rice']);
    $listing = Listing::where('product_variant_id', $product->variants()->first()->id)->sole();

    $declaration = SellerProductDeclaration::factory()->create([
        'seller_profile_id' => $listing->seller_profile_id,
        'product_id' => $product->id,
        'fssai_licence' => '10020011000123',
    ]);

    expect($declaration->fresh()->fssai_licence)->toBe('10020011000123');
});

test('a seller can submit a food product with its package size, order limit and FSSAI licence', function () {
    $this->seed(StarterProductTypesSeeder::class);
    $type = Vertical::where('slug', 'atta-flours')->sole();
    $user = User::factory()->create();
    $seller = SellerProfile::factory()->withStore()->create(['user_id' => $user->id, 'status' => SellerStatus::Approved]);

    $wizard = Livewire::actingAs($user)->test('pages::seller.products-create')
        ->call('startNewProduct')
        ->call('selectVertical', $type->id)
        ->assertSet('currentStep', 2)
        ->set('uploadedImages', [wizardPhoto()])
        ->call('savePhotos')
        ->assertSet('currentStep', 3)
        ->assertSee('Food information')
        ->assertSee('As printed on the pack')
        ->set('title', 'Whole Wheat Atta')
        ->set('description', 'Stoneground whole wheat flour in a sealed pack.')
        ->set('food_mark', 'veg')
        ->set('specs.shelf_life', '6 months')
        ->set('specs.ingredients', 'Whole wheat')
        ->call('saveDetails')
        ->assertSet('currentStep', 4)
        ->call('toggleVariantOption', 'pack_size', '500_g')
        ->call('toggleVariantOption', 'pack_size', '1_kg')
        ->set('variantRows.1.mrp', '180')
        ->set('variantRows.1.selling_price', '160')
        ->set('variantRows.1.stock', '10')
        ->set('variantRows.1.net_quantity', '1')
        ->set('variantRows.1.net_quantity_unit', 'kg')
        ->set('variantRows.0.mrp', '100')
        ->set('variantRows.0.selling_price', '90')
        ->set('variantRows.0.stock', '20')
        ->set('variantRows.0.net_quantity', '500')
        ->set('variantRows.0.max_per_order', '0')
        ->call('saveVariants')
        ->assertHasErrors(['variantRows.0.net_quantity_unit', 'variantRows.0.max_per_order'])
        ->set('variantRows.0.net_quantity_unit', 'g')
        ->set('variantRows.0.max_per_order', '3')
        ->call('saveVariants')
        ->assertHasNoErrors()
        ->assertSet('currentStep', 5)
        ->assertSee('500 g')
        ->assertSeeHtml('data-test="declaration-fssai"')
        ->assertDontSeeHtml('data-test="declaration-bis"');

    $draft = Product::findOrFail($wizard->get('draftProductId'));
    $variants = $draft->variants()->get()->keyBy(fn ($variant) => $variant->variant_attributes['pack_size']);
    $variant = $variants['500_g'];
    expect($draft->food_mark)->toBe(FoodMark::Veg)
        ->and($variant->netQuantityLabel())->toBe('500 g')
        ->and($variants['1_kg']->netQuantityLabel())->toBe('1 kg')
        ->and($variant->listings()->sole()->max_per_order)->toBe(3);

    Livewire::withQueryParams(['draft' => $draft->id])->actingAs($user)->test('pages::seller.products-create')
        ->assertSet('currentStep', 5)
        ->assertSet('variantRows.0.max_per_order', '3')
        ->set('declaration', validDeclaration())
        ->call('submitToQc')
        ->assertHasErrors('declaration.fssai_licence')
        ->set('declaration.fssai_licence', '123abc')
        ->call('submitToQc')
        ->assertHasErrors('declaration.fssai_licence')
        ->set('declaration.fssai_licence', '10020011000123')
        ->call('submitToQc')
        ->assertHasNoErrors()
        ->assertRedirect(route('seller.dashboard'));

    expect($draft->fresh()->qc_status)->toBe(ProductQcStatus::QcPending)
        ->and($draft->sellerDeclarations()->where('seller_profile_id', $seller->id)->sole()->fssai_licence)
        ->toBe('10020011000123');
});

test('the review step asks for BIS on toys and omits the food licence', function () {
    $this->seed(StarterProductTypesSeeder::class);
    $type = Vertical::where('slug', 'learning-toys')->sole();
    $user = User::factory()->create();
    SellerProfile::factory()->create(['user_id' => $user->id, 'status' => SellerStatus::Approved]);

    Livewire::actingAs($user)->test('pages::seller.products-create')
        ->call('startNewProduct')
        ->call('selectVertical', $type->id)
        ->set('currentStep', 5)
        ->assertSeeHtml('data-test="declaration-bis"')
        ->assertDontSeeHtml('data-test="declaration-fssai"');
});
