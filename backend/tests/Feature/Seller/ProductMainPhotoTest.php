<?php

use App\Enums\BrandStatus;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use Livewire\Livewire;

function mainPhotoProduct(ProductQcStatus $qc = ProductQcStatus::Approved): array
{
    $user = User::factory()->create();
    $seller = SellerProfile::factory()->create(['user_id' => $user->id, 'status' => SellerStatus::Approved]);
    $brand = Brand::create(['name' => 'Lumo', 'status' => BrandStatus::Approved]);
    $vert = Vertical::create(['category_id' => Category::create(['name' => 'Lamps'])->id, 'name' => 'LED lamps', 'hsn_code' => '9405', 'gst_rate' => 18.0]);
    $product = Product::create([
        'vertical_id' => $vert->id, 'brand_id' => $brand->id, 'title' => 'Cricket photo lamp',
        'description' => 'A lamp', 'created_by' => $seller->id, 'qc_status' => $qc,
    ]);
    $img = fn (int $order, bool $primary, ProductImageStatus $status = ProductImageStatus::Live) => ProductImage::create([
        'product_id' => $product->id, 'path' => "product-images/p{$order}.jpg", 'sort_order' => $order, 'is_primary' => $primary, 'status' => $status,
    ]);

    return [$user, $product, $img(1, true), $img(2, false), $img(3, false, ProductImageStatus::PendingAdd)];
}

test('seller makes a live photo the main one straight away, with no QC review', function () {
    [$user, $product, $first, $second] = mainPhotoProduct();

    Livewire::actingAs($user)
        ->test('pages::seller.products-edit', ['product' => $product])
        ->assertSee('Make main')
        ->call('makePrimaryImage', $second->id)
        ->assertHasNoErrors();

    expect($second->fresh()->is_primary)->toBeTrue()
        ->and($first->fresh()->is_primary)->toBeFalse()
        ->and($product->fresh()->edit_pending)->toBeFalsy()
        ->and($product->fresh()->qc_status)->toBe(ProductQcStatus::Approved);
});

test('a photo still waiting for QC cannot be made main', function () {
    [$user, $product, $first, , $pending] = mainPhotoProduct();

    Livewire::actingAs($user)
        ->test('pages::seller.products-edit', ['product' => $product])
        ->assertDontSeeHtml('data-test="make-main-'.$pending->id.'"')
        ->call('makePrimaryImage', $pending->id)
        ->assertNotFound();

    expect($first->fresh()->is_primary)->toBeTrue()
        ->and($pending->fresh()->is_primary)->toBeFalse();
});

test('another seller cannot change the main photo', function () {
    [, $product, $first, $second] = mainPhotoProduct();
    $other = User::factory()->create();
    SellerProfile::factory()->create(['user_id' => $other->id, 'status' => SellerStatus::Approved]);

    Livewire::actingAs($other)
        ->test('pages::seller.products-edit', ['product' => $product])
        ->call('makePrimaryImage', $second->id)
        ->assertForbidden();

    expect($first->fresh()->is_primary)->toBeTrue();
});

test('deleting the main photo of a product not yet live makes the next photo main', function () {
    [$user, $product, $first, $second] = mainPhotoProduct(ProductQcStatus::QcPending);

    Livewire::actingAs($user)
        ->test('pages::seller.products-edit', ['product' => $product])
        ->call('removeImage', $first->id);

    expect(ProductImage::find($first->id))->toBeNull()
        ->and($second->fresh()->is_primary)->toBeTrue();
});
