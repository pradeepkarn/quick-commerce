<?php

use App\Enums\AttributeType;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\VariantQcStatus;
use App\Models\Admin;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\VerticalAttribute;
use App\Services\UpidGenerator;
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
    // Each storefront visit uses the shopper's login, whoever the test last signed in as
    $this->url = function () {
        auth()->shouldUse('web');

        return route('product.show', ['slug' => $this->product->fresh()->slug, 'upid' => $this->variant->upid]);
    };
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
    $this->get(($this->url)())->assertOk()->assertSee('Wooden Train Set')->assertDontSee('with Tracks');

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
    $this->get(($this->url)())->assertOk()->assertSee('with Tracks');
});

test('rejecting the edit drops only the changes; the product, its variants and photos stay as they were', function () {
    $kept = ProductImage::create(['product_id' => $this->product->id, 'path' => 'product-images/kept.jpg', 'sort_order' => 0, 'is_primary' => true, 'status' => ProductImageStatus::Live]);
    Livewire::actingAs($this->seller->user)
        ->test('pages::seller.products-edit', ['product' => $this->product->fresh()])
        ->call('removeImage', $kept->id);
    $added = ProductImage::create(['product_id' => $this->product->id, 'path' => 'product-images/new.jpg', 'sort_order' => 1, 'is_primary' => false, 'status' => ProductImageStatus::PendingAdd]);
    editLiveProduct('Cheapest Train Ever');

    // Removing a photo did not take the product off sale either
    $this->get(($this->url)())->assertOk();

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

    $this->get(($this->url)())->assertOk()->assertSee('Wooden Train Set');
    Livewire::actingAs($this->seller->user)->test('pages::seller.products-edit', ['product' => $product])
        ->assertSee('Your last changes were not approved:')
        ->assertSee('Price claims are not allowed in titles.');
});

test('product page option buttons show the admin labels in the admin order', function () {
    VerticalAttribute::create([
        'vertical_id' => $this->product->vertical_id, 'name' => 'Colour', 'code' => 'colour', 'type' => AttributeType::Select, 'is_variant' => true,
        'options' => [
            ['label' => 'Navy Blue', 'value' => 'navy-blue', 'is_active' => true],
            ['label' => 'Bright Red', 'value' => 'red', 'is_active' => true],
        ],
    ]);
    $this->variant->update(['variant_attributes' => ['colour' => 'red'], 'variant_key' => 'colour:red']);
    ProductVariant::create([
        'product_id' => $this->product->id, 'upid' => UpidGenerator::generate(), 'variant_key' => 'colour:navy-blue',
        'variant_attributes' => ['colour' => 'navy-blue'], 'qc_status' => VariantQcStatus::Approved,
    ]);

    $page = $this->get(($this->url)())->assertOk()->getContent();
    // Just the option picker, not the title or breadcrumbs
    $html = substr($page, strpos($page, 'Multi-Attribute Variant Selector'));

    expect($html)->toContain('Navy Blue')->toContain('Bright Red')
        ->and(preg_match('/>\s*navy-blue\s*</', $html))->toBe(0)
        ->and(strpos($html, 'Navy Blue'))->toBeLessThan(strpos($html, 'Bright Red'));
});
