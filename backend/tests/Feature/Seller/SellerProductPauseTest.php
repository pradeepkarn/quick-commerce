<?php

use App\Enums\ListingStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Listing;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\UpidGenerator;
use Illuminate\Support\Str;
use Livewire\Livewire;

test('a seller pauses a whole product and resumes it; only their own offers change', function () {
    $product = makeSearchableProduct(['title' => 'Dino Night Lamp']);
    $seller = $product->listings()->first()->sellerProfile;

    // A second option of the same seller, and another seller's offer on the same product
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => ['colour' => 'blue'], 'qc_status' => VariantQcStatus::Approved]);
    $mine = Listing::create(['seller_profile_id' => $seller->id, 'product_variant_id' => $variant->id, 'sku' => 'SKU-'.Str::random(8), 'mrp' => 150000, 'selling_price' => 120000, 'stock' => 5, 'status' => ListingStatus::Active]);
    $other = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $theirs = Listing::create(['seller_profile_id' => $other->id, 'product_variant_id' => $variant->id, 'sku' => 'SKU-'.Str::random(8), 'mrp' => 150000, 'selling_price' => 110000, 'stock' => 5, 'status' => ListingStatus::Active]);

    Livewire::actingAs($seller->user)
        ->test('pages::seller.products-index')
        ->assertSeeHtml('data-test="pause-'.$product->id.'"')
        ->call('pauseProduct', $product->id)
        ->assertSee('is paused')
        ->assertSeeHtml('data-test="paused-badge-'.$product->id.'"')
        ->set('status_filter', 'paused')
        ->assertSee('Dino Night Lamp')
        ->assertSet('counts.paused', 1);

    $statuses = Listing::where('seller_profile_id', $seller->id)->pluck('status')->unique()->values()->all();
    expect($statuses)->toBe([ListingStatus::Inactive])
        ->and($mine->fresh()->isPubliclyVisible())->toBeFalse()
        ->and($theirs->fresh()->status)->toBe(ListingStatus::Active)
        ->and($theirs->fresh()->isPubliclyVisible())->toBeTrue();

    Livewire::actingAs($seller->user)
        ->test('pages::seller.products-index')
        ->call('resumeProduct', $product->id)
        ->assertSee('back on sale')
        ->assertSeeHtml('data-test="pause-'.$product->id.'"');

    expect(Listing::where('seller_profile_id', $seller->id)->pluck('status')->unique()->values()->all())->toBe([ListingStatus::Active])
        ->and($mine->fresh()->isPubliclyVisible())->toBeTrue();
});

test('a seller cannot pause or resume another seller\'s offers', function () {
    $product = makeSearchableProduct(['title' => 'Someone Else Lamp']);
    $intruder = User::factory()->create();
    SellerProfile::factory()->create(['user_id' => $intruder->id, 'status' => SellerStatus::Approved]);

    Livewire::actingAs($intruder)
        ->test('pages::seller.products-index')
        ->call('pauseProduct', $product->id);

    expect($product->listings()->first()->status)->toBe(ListingStatus::Active);
});

test('resuming leaves draft offers alone', function () {
    $product = makeSearchableProduct(['title' => 'Draft Offer Lamp']);
    $listing = $product->listings()->first();
    $listing->update(['status' => ListingStatus::Draft]);

    Livewire::actingAs($listing->sellerProfile->user)
        ->test('pages::seller.products-index')
        ->assertDontSeeHtml('data-test="pause-'.$product->id.'"')
        ->assertDontSeeHtml('data-test="resume-'.$product->id.'"')
        ->call('resumeProduct', $product->id);

    expect($listing->fresh()->status)->toBe(ListingStatus::Draft);
});

test('a paused or out-of-stock product is not flagged as needing an update; a product with no valid offer still is', function () {
    $product = makeSearchableProduct(['title' => 'Ship Wheel Pen Holder']);
    $listing = $product->listings()->first();

    $listing->update(['status' => ListingStatus::Inactive, 'stock' => 0]);
    expect($product->fresh()->variantIssues())->toBe([])
        ->and($product->fresh()->flagNeedsUpdate())->toBeFalse();

    // A product flagged under the old rule is cleared by the data fix
    $product->update(['needs_update' => true, 'needs_update_reason' => [['variant_id' => null, 'code' => 'no_active_variants', 'message' => 'Product has no valid active variants listed.']]]);
    (require database_path('migrations/2026_11_09_000002_clear_needs_update_on_paused_products.php'))->up();
    expect($product->fresh()->needs_update)->toBeFalse();

    // Still a fault: the only offer is unfinished
    $listing->update(['status' => ListingStatus::Draft]);
    expect(collect($product->fresh()->variantIssues())->pluck('code')->all())->toContain('no_active_variants');
});
