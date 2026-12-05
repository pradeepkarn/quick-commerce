<?php

use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\VariantQcStatus;
use App\Models\Admin;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Artisan::call('permissions:sync');
    Storage::fake('public');

    $this->product = makeSearchableProduct(['title' => 'Wooden Train Set']);
    $this->variant = $this->product->variants()->first();
    $this->seller = $this->variant->listings()->first()->sellerProfile;
    $this->product->update(['created_by' => $this->seller->id, 'generic_name' => 'Toy train', 'net_quantity' => 1, 'net_quantity_unit' => 'count']);
    $this->product->refresh();
    // What a shopper sees: the customer app's product endpoint
    $this->url = fn () => route('api.v1.customer.products.show', ['id' => $this->product->id]);
    $this->admin = Admin::factory()->superAdmin()->create();
});

function editLiveProduct(string $title): void
{
    Livewire::actingAs(test()->seller->user)
        ->test('pages::seller.products-edit', ['product' => test()->product->fresh()])
        ->set('title', $title)
        ->call('saveCatalogContent')
        ->assertRedirect(route('seller.products.index'));

    // The edit page closes; My Products says what happens next
    expect(session('status'))->toContain('The current version stays live');
}

test('a creator edit to a live product leaves it on sale until QC decides', function () {
    editLiveProduct('Wooden Train Set with Tracks');

    $product = $this->product->fresh();
    expect($product->qc_status)->toBe(ProductQcStatus::Approved)
        ->and($product->edit_pending)->toBeTrue()
        ->and($product->title)->toBe('Wooden Train Set')
        ->and($product->pending_changes['title'])->toBe('Wooden Train Set with Tracks');

    // Customers still see and can buy the live version
    $this->withHeader('X-Store-Id', $this->variant->listings()->firstOrFail()->store_id)->get(($this->url)())->assertOk()->assertSee('Wooden Train Set')->assertDontSee('with Tracks');

    // QC sees it waiting; the seller sees why nothing changed yet
    expect(Product::awaitingReview()->pluck('id')->all())->toBe([$product->id]);
    Livewire::actingAs($this->admin, 'admin')->test('pages::admin.catalog.products')
        ->assertSee('Edit to review')
        ->assertSee('Wooden Train Set');
    Livewire::actingAs($this->seller->user)->test('pages::seller.products-edit', ['product' => $product])
        ->assertSee('Your changes are waiting for QC.');
});

test('approving the edit puts the changes live', function () {
    editLiveProduct('Wooden Train Set with Tracks');

    Livewire::actingAs($this->admin, 'admin')->test('pages::admin.catalog.products')
        ->call('approveProduct', $this->product->id);

    $product = $this->product->fresh();
    expect($product->qc_status)->toBe(ProductQcStatus::Approved)
        ->and($product->edit_pending)->toBeFalse()
        ->and($product->pending_changes)->toBeNull()
        ->and($product->title)->toBe('Wooden Train Set with Tracks');
    $this->withHeader('X-Store-Id', $this->variant->listings()->firstOrFail()->store_id)->get(($this->url)())->assertOk()->assertSee('with Tracks');
});

test('rejecting the edit drops only the changes; the product, its variants and photos stay as they were', function () {
    $kept = ProductImage::create(['product_id' => $this->product->id, 'path' => 'product-images/kept.jpg', 'sort_order' => 0, 'is_primary' => true, 'status' => ProductImageStatus::Live]);
    Livewire::actingAs($this->seller->user)
        ->test('pages::seller.products-edit', ['product' => $this->product->fresh()])
        ->call('removeImage', $kept->id);
    $added = ProductImage::create(['product_id' => $this->product->id, 'path' => 'product-images/new.jpg', 'sort_order' => 1, 'is_primary' => false, 'status' => ProductImageStatus::PendingAdd]);
    editLiveProduct('Cheapest Train Ever');

    // Removing a photo did not take the product off sale either
    $this->withHeader('X-Store-Id', $this->variant->listings()->firstOrFail()->store_id)->get(($this->url)())->assertOk();

    Livewire::actingAs($this->admin, 'admin')->test('pages::admin.catalog.products')
        ->call('openReviewModal', $this->product->id)
        ->assertSee('Reject Changes')
        ->call('openRejectModal', $this->product->id)
        ->set('rejection_reason', 'Price claims are not allowed in titles.')
        ->call('confirmReject')
        ->assertSee('The live product is unchanged.');

    $product = $this->product->fresh();
    expect($product->qc_status)->toBe(ProductQcStatus::Approved)
        ->and($product->edit_pending)->toBeFalse()
        ->and($product->pending_changes)->toBeNull()
        ->and($product->title)->toBe('Wooden Train Set')
        ->and($product->edit_rejected_reason)->toBe('Price claims are not allowed in titles.')
        ->and($this->variant->fresh()->qc_status)->toBe(VariantQcStatus::Approved)
        ->and($kept->fresh()->status)->toBe(ProductImageStatus::Live)
        ->and(ProductImage::find($added->id))->toBeNull();

    $this->withHeader('X-Store-Id', $this->variant->listings()->firstOrFail()->store_id)->get(($this->url)())->assertOk()->assertSee('Wooden Train Set');
    Livewire::actingAs($this->seller->user)->test('pages::seller.products-edit', ['product' => $product])
        ->assertSee('Your last changes were not approved:')
        ->assertSee('Price claims are not allowed in titles.');
});
