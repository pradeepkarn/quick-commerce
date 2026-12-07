<?php

use App\Catalog\Models\SellerProductDeclaration;
use App\Enums\BrandStatus;
use App\Enums\ProductQcStatus;
use App\Enums\VariantQcStatus;
use App\Models\Brand;
use App\Models\Listing;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\StoreStaff;
use App\Models\User;
use App\Models\Vertical;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Tenancy\MerchantScope;

/**
 * Isolation through the seller API: two merchants, two stores in one of them, and every role. Each case checks
 * lists and counts, direct IDs and forged store selections, and that refused writes change nothing.
 */
beforeEach(function () {
    $this->m1 = SellerProfile::factory()->approved()->create();
    $this->m2 = SellerProfile::factory()->approved()->create();
    $this->a = Store::factory()->create(['merchant_id' => $this->m1->id, 'name' => 'A Market']);
    $this->b = Store::factory()->create(['merchant_id' => $this->m1->id, 'name' => 'B Market']);
    $this->c = Store::factory()->create(['merchant_id' => $this->m2->id, 'name' => 'C Market']);
    $this->buyer = User::factory()->create();

    $this->orderA = appTestOrder($this->buyer, $this->m1, 'accepted', store: $this->a);
    appTestOrder($this->buyer, $this->m1, 'accepted', store: $this->a);
    $this->orderB = appTestOrder($this->buyer, $this->m1, 'accepted', store: $this->b);
    $this->orderC = appTestOrder($this->buyer, $this->m2, 'accepted', store: $this->c);
    $this->listingB = Listing::query()->where('store_id', $this->b->id)->firstOrFail();
    $this->listingC = Listing::query()->where('store_id', $this->c->id)->firstOrFail();

    $this->manager = staffMember($this->a, StoreStaffRole::Manager);
    $this->b->staff()->create(['user_id' => $this->manager->id, 'role' => StoreStaffRole::Picker]);
});

test('lists and counts cover only the selected store, for the owner and for staff', function () {
    $this->withToken(staffToken($this->m1->user));
    $this->withHeader('X-Store-Id', $this->a->id);
    $this->getJson('/api/v1/seller/products')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/seller/orders')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/seller/dashboard')->assertOk()->assertJsonPath('data.storeName', 'A Market')
        ->assertJsonPath('data.activeListings', 2)->assertJsonPath('data.appOrdersCount', 2);
    $this->withHeader('X-Store-Id', $this->b->id);
    $this->getJson('/api/v1/seller/products')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/seller/orders')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->orderB->id);

    // The same person is a manager in A and a picker in B: the store picked decides the role
    $this->withToken(staffToken($this->manager));
    $this->withHeader('X-Store-Id', $this->a->id)->getJson('/api/v1/seller/products')->assertOk()->assertJsonCount(2, 'data');
    $this->withHeader('X-Store-Id', $this->b->id)->getJson('/api/v1/seller/products')->assertForbidden();
    $this->withHeader('X-Store-Id', $this->b->id)->getJson('/api/v1/seller/orders')->assertOk()->assertJsonCount(1, 'data');
});

test('direct IDs from another store or merchant are not found and change nothing', function () {
    $this->withToken(staffToken($this->manager))->withHeader('X-Store-Id', $this->a->id);
    $this->patchJson("/api/v1/seller/listings/{$this->listingB->id}", ['stock' => 0])->assertNotFound();
    $this->patchJson("/api/v1/seller/listings/{$this->listingC->id}", ['stock' => 0])->assertNotFound();
    $this->postJson("/api/v1/seller/orders/{$this->orderB->id}/advance")->assertNotFound();
    $this->postJson("/api/v1/seller/orders/{$this->orderC->id}/advance")->assertNotFound();

    $this->withToken(staffToken($this->m1->user))->withHeader('X-Store-Id', $this->a->id);
    $this->patchJson("/api/v1/seller/listings/{$this->listingC->id}", ['stock' => 0])->assertNotFound();
    $this->getJson("/api/v1/seller/stores/{$this->c->id}/staff")->assertNotFound();
    $this->postJson("/api/v1/seller/stores/{$this->c->id}/staff", ['phone' => $this->manager->phone, 'role' => 'manager'])->assertNotFound();

    $this->assertDatabaseHas('listings', ['id' => $this->listingB->id, 'stock' => $this->listingB->stock]);
    $this->assertDatabaseHas('listings', ['id' => $this->listingC->id, 'stock' => $this->listingC->stock]);
    $this->assertDatabaseHas('customer_orders', ['id' => $this->orderB->id, 'status' => 'accepted']);
    $this->assertDatabaseHas('customer_orders', ['id' => $this->orderC->id, 'status' => 'accepted']);
    expect(StoreStaff::withoutGlobalScope(MerchantScope::class)->where('store_id', $this->c->id)->count())->toBe(0);
});

test('a forged or unknown store selection gives no store at all', function () {
    $this->withToken(staffToken($this->m1->user));
    foreach ([$this->c->id, 'not-a-store', strtoupper((string) str()->ulid())] as $forged) {
        $this->withHeader('X-Store-Id', $forged);
        $this->getJson('/api/v1/seller/orders')->assertUnprocessable();
        $this->getJson('/api/v1/seller/products')->assertUnprocessable();
        $this->patchJson("/api/v1/seller/listings/{$this->listingC->id}", ['stock' => 0])->assertUnprocessable();
    }
    $this->assertDatabaseHas('listings', ['id' => $this->listingC->id, 'stock' => $this->listingC->stock]);
});

test('a barcode lookup shows only the selected store\'s own listing', function () {
    $barcode = '8901234500017';
    $this->listingB->variant->update(['barcode' => $barcode]);

    $this->withToken(staffToken($this->m1->user));
    $this->withHeader('X-Store-Id', $this->b->id)->getJson("/api/v1/seller/products/barcode/{$barcode}")->assertOk()
        ->assertJsonPath('data.listing.listingId', (string) $this->listingB->id);
    $this->withHeader('X-Store-Id', $this->a->id)->getJson("/api/v1/seller/products/barcode/{$barcode}")->assertOk()
        ->assertJsonPath('data.listing', null);
});

test('removing one membership leaves only the other store and its role', function () {
    $token = staffToken($this->manager);
    StoreStaff::withoutGlobalScope(MerchantScope::class)->where('store_id', $this->a->id)->where('user_id', $this->manager->id)->delete();

    $this->withToken($token)->getJson('/api/v1/seller/stores')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->b->id)->assertJsonPath('data.0.role', 'picker');
    $this->withHeader('X-Store-Id', $this->a->id)->getJson('/api/v1/seller/orders')->assertUnprocessable();
    $this->withHeader('X-Store-Id', $this->b->id)->patchJson("/api/v1/seller/listings/{$this->listingB->id}", ['stock' => 0])->assertForbidden();
    $this->assertDatabaseHas('listings', ['id' => $this->listingB->id, 'stock' => $this->listingB->stock]);
});

test('a product added in the app waits for QC, has no made-up declaration and stays private to its merchant', function () {
    $vertical = Vertical::query()->firstOrFail();
    $body = ['verticalId' => $vertical->id, 'title' => 'Fresh Paneer', 'brandName' => 'Village Dairy Co', 'barcode' => '8909990000011',
        'netQuantity' => 200, 'netQuantityUnit' => 'g', 'mrp' => 9000, 'price' => 8500, 'stock' => 10];

    $this->withToken(staffToken($this->manager))->withHeader('X-Store-Id', $this->a->id);
    $listingId = $this->postJson('/api/v1/seller/products', $body)->assertCreated()->assertJsonPath('data.qcStatus', 'qc_pending')->json('data.listingId');
    $this->postJson('/api/v1/seller/products', $body)->assertUnprocessable()->assertJsonPath('error.fields.barcode.0', 'This barcode is already in the catalogue.');

    $listing = Listing::withoutGlobalScope(MerchantScope::class)->with('variant.product')->findOrFail($listingId);
    $product = $listing->variant->product;
    expect($listing->store_id)->toBe($this->a->id)
        ->and($product->qc_status)->toBe(ProductQcStatus::QcPending)
        ->and($listing->variant->qc_status)->toBe(VariantQcStatus::QcPending)
        ->and($product->created_by)->toBe($this->m1->id)
        ->and(Brand::query()->where('slug', 'village-dairy-co')->value('status'))->toBe(BrandStatus::Pending)
        ->and(SellerProductDeclaration::withoutGlobalScope(MerchantScope::class)->where('product_id', $product->id)->count())->toBe(0);

    // Off sale for customers, and another merchant's barcode lookup shows minimal pending state with no private details
    $this->flushHeaders();
    $this->withHeaders(['X-Store-Id' => $this->a->id, 'X-Device-Id' => 'dev-1'])->getJson("/api/v1/customer/products/{$product->id}")->assertNotFound();
    $this->withToken(staffToken($this->m2->user))->withHeader('X-Store-Id', $this->c->id)
        ->getJson('/api/v1/seller/products/barcode/8909990000011')->assertOk()
        ->assertJsonPath('data.state', 'pending')
        ->assertJsonPath('data.mine', false)
        ->assertJsonPath('data.listing', null)
        ->assertJsonPath('data.missingDetails', [])
        ->assertJsonPath('data.rejectionReason', null);
});
