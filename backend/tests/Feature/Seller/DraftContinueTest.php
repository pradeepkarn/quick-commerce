<?php

use App\Catalog\Models\SellerProductDeclaration;
use App\Enums\SellerStatus;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use Livewire\Livewire;

function draftSeller(): User
{
    $user = User::factory()->create();
    SellerProfile::factory()->withStore()->create(['user_id' => $user->id, 'status' => SellerStatus::Approved]);

    return $user;
}

function sellerDraft(User $user, array $attributes = []): Product
{
    return Product::factory()->draft()->create([
        'created_by' => $user->sellerProfile->id,
        'title' => 'Wooden Train Set',
        'description' => 'Twenty piece wooden train set with tracks.',
        ...$attributes,
    ]);
}

test('continue opens the chosen draft, not just the newest one', function () {
    $user = draftSeller();
    $older = sellerDraft($user, ['title' => 'Older Puzzle Draft', 'generic_name' => null]);
    sellerDraft($user, ['title' => 'Newest Draft Product']);

    Livewire::withQueryParams(['draft' => $older->id])
        ->actingAs($user)
        ->test('pages::seller.products-create')
        ->assertSet('draftProductId', $older->id)
        ->assertSet('title', 'Older Puzzle Draft')
        ->assertSet('isCreatingNew', true)
        ->assertSet('currentStep', 2);
});

test('a resumed draft opens at its first unfinished step', function () {
    $user = draftSeller();
    $photo = fn (Product $p) => ProductImage::create(['product_id' => $p->id, 'path' => 'product-images/train.jpg', 'sort_order' => 0, 'is_primary' => true]);
    $open = fn (Product $p) => Livewire::withQueryParams(['draft' => $p->id])->actingAs($user)->test('pages::seller.products-create');

    // No photos yet: photos come first
    $open(sellerDraft($user))->assertSet('currentStep', 2);

    $untitled = sellerDraft($user, ['title' => 'Untitled Draft Product', 'description' => '']);
    $photo($untitled);
    $open($untitled)->assertSet('currentStep', 3)->assertSet('title', '');

    $detailsDone = sellerDraft($user);
    $photo($detailsDone);
    $open($detailsDone)->assertSet('currentStep', 4);

    $ready = sellerDraft($user);
    $photo($ready);
    $variant = ProductVariant::factory()->create(['product_id' => $ready->id, 'variant_attributes' => []]);
    Listing::factory()->create(['product_variant_id' => $variant->id, 'seller_profile_id' => $user->sellerProfile->id]);
    $open($ready)->assertSet('currentStep', 5)->assertSeeHtml('data-test="declaration-form"');

    SellerProductDeclaration::factory()->create(['seller_profile_id' => $user->sellerProfile->id, 'product_id' => $ready->id]);
    $open($ready)->assertSet('currentStep', 5);
});

test('another seller\'s draft cannot be continued', function () {
    $owner = draftSeller();
    $draft = sellerDraft($owner);

    Livewire::withQueryParams(['draft' => $draft->id])
        ->actingAs(draftSeller())
        ->test('pages::seller.products-create')
        ->assertNotFound();
});

test('continuing a product that already left draft goes to its edit page', function () {
    $user = draftSeller();
    $submitted = Product::factory()->qcPending()->create(['created_by' => $user->sellerProfile->id]);

    Livewire::withQueryParams(['draft' => $submitted->id])
        ->actingAs($user)
        ->test('pages::seller.products-create')
        ->assertRedirect(route('seller.products.edit', $submitted));
});

test('my products offers continue on drafts', function () {
    $user = draftSeller();
    $draft = sellerDraft($user);

    Livewire::actingAs($user)
        ->test('pages::seller.products-index')
        ->set('status_filter', 'draft')
        ->assertSee(route('seller.products.create', ['draft' => $draft->id]), false)
        ->call('openDetailModal', $draft->id)
        ->assertSee('Continue Draft');
});

test('edit page sends the creator\'s draft to the wizard and hides others\' drafts', function () {
    $user = draftSeller();
    $draft = sellerDraft($user);

    Livewire::actingAs($user)
        ->test('pages::seller.products-edit', ['product' => $draft])
        ->assertRedirect(route('seller.products.create', ['draft' => $draft->id]));

    Livewire::actingAs(draftSeller())
        ->test('pages::seller.products-edit', ['product' => $draft])
        ->assertNotFound();

    expect($draft->fresh()->qc_status->value)->toBe('draft');
});

test('save as draft keeps the draft and leaves the wizard for my products', function () {
    $user = draftSeller();
    $draft = sellerDraft($user);

    Livewire::actingAs($user)->test('pages::seller.products-create')
        ->call('loadDraft', $draft)
        ->set('title', 'Wooden Train Set, 20 pieces')
        ->call('saveDraftAndClose')
        ->assertRedirect(route('seller.products.index'));

    expect($draft->fresh()->title)->toBe('Wooden Train Set, 20 pieces')
        ->and(session('status'))->toContain('saved');
});
