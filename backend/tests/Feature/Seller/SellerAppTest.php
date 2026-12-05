<?php

use App\Enums\BrandStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use Livewire\Livewire;

// The seller side as a phone app (S1): its own app details, a bottom menu on phones, and a back arrow on inner pages

test('the seller app installs on its own, separate from the shop', function () {
    $seller = json_decode((string) file_get_contents(public_path('seller.webmanifest')), true);

    expect($seller)->id->toBe('/seller')->scope->toBe('/seller')->start_url->toBe('/seller')
        ->and($seller['id'])->not->toBe(json_decode((string) file_get_contents(public_path('site.webmanifest')), true)['id'])
        ->and(file_get_contents(public_path('seller-sw.js')))->toContain('/offline.html');
});

test('an approved seller gets the phone menu with Add, and More opens the full menu', function () {
    $user = User::factory()->create();
    SellerProfile::factory()->withStore()->approved()->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('seller.dashboard'))->assertOk()
        ->assertSee('data-test="seller-tabs"', false)->assertSee('data-test="seller-tab-add"', false)
        ->assertSee('data-test="seller-tab-more"', false)->assertSee('x-on:click="mobileMenuOpen = true"', false)
        ->assertSee('href="/seller.webmanifest"', false)->assertSee("register('/seller-sw.js'", false)
        ->assertDontSee('data-test="topbar-back"', false);

    // An inner page shows a back arrow to its list
    $this->get(route('seller.support.create'))->assertOk()
        ->assertSee('data-test="topbar-back"', false)->assertSee('href="'.route('seller.support.index').'"', false);
});

test('while signing up the seller keeps the plain menu (no phone tabs)', function () {
    $user = User::factory()->create();
    SellerProfile::factory()->withStore()->pending()->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('seller.fees.calculator'))->assertOk()->assertDontSee('data-test="seller-tabs"', false);
});

test('Add Product on a phone: the step in words, camera or phone photos, and Back / Next kept in reach', function () {
    $brand = Brand::create(['name' => 'Generic', 'slug' => 'generic-'.uniqid(), 'status' => BrandStatus::Approved]);
    $vertical = Vertical::create(['category_id' => Category::create(['name' => 'Toys'])->id, 'name' => 'Stacking Toys', 'hsn_code' => '9503', 'gst_rate' => 12.0]);
    $user = User::factory()->create();
    SellerProfile::factory()->withStore()->approved()->create(['user_id' => $user->id]);

    Livewire::actingAs($user)->test('pages::seller.products-create')
        ->call('startNewProduct')->call('selectVertical', $vertical->id)->call('selectBrand', $brand->id)
        ->assertSet('currentStep', 2)
        ->assertSeeHtml('data-test="step-name">Step 2 of 5 · Photos')
        ->assertSeeHtml('data-test="photo-buttons"')->assertSeeHtml('capture="environment"')
        ->assertSeeHtml('id="prod-photos"')
        ->assertSeeHtml('data-test="step-actions"')->assertSeeHtml('data-test="photos-next-btn"');
});
