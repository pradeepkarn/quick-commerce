<?php

use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Models\Listing;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\User;
use App\Settlements\Enums\SettlementStatus;
use App\Settlements\Models\SellerOrderSettlement;
use App\Stores\Enums\StoreStaffRole;

// Chunk 5 leftovers in the seller app: listing an approved catalogue product by barcode, onboarding status, payouts.

beforeEach(function () {
    $this->merchant = SellerProfile::factory()->approved()->create();
    $this->store = testStore($this->merchant->id);
    $this->owner = staffToken($this->merchant->user);

    // Another merchant's approved product, already in the shared catalogue with a barcode
    $other = SellerProfile::factory()->approved()->create();
    $this->product = makeSearchableProduct(['title' => 'Amul Butter 100 g'], $other);
    $this->variant = $this->product->variants()->firstOrFail();
    $this->variant->update(['barcode' => '8901262010016']);
});

test('staff list an approved catalogue product in their store at their own price and stock', function () {
    $this->withToken($this->owner)->getJson('/api/v1/seller/products/barcode/8901262010016')->assertOk()
        ->assertJsonPath('data.listing', null)
        ->assertJsonPath('data.catalogProduct.variantId', (string) $this->variant->id);

    $this->postJson('/api/v1/seller/listings', ['variantId' => (string) $this->variant->id, 'mrp' => 6000, 'price' => 6500, 'stock' => 5])
        ->assertUnprocessable()->assertJsonPath('error.fields.price.0', 'Selling price cannot exceed MRP.');

    $this->postJson('/api/v1/seller/listings', ['variantId' => (string) $this->variant->id, 'mrp' => 6000, 'price' => 5800, 'stock' => 12])
        ->assertCreated()
        ->assertJsonPath('data.title', 'Amul Butter 100 g')
        ->assertJsonPath('data.price', 5800)
        ->assertJsonPath('data.stock', 12)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.needsDeclaration', false);

    $this->assertDatabaseHas('listings', ['store_id' => $this->store->id, 'product_variant_id' => $this->variant->id, 'selling_price' => 5800, 'status' => ListingStatus::Active->value]);
    $this->getJson('/api/v1/seller/products/barcode/8901262010016')->assertOk()->assertJsonPath('data.listing.stock', 12);

    // Twice is refused; scanning again edits the existing listing instead
    $this->postJson('/api/v1/seller/listings', ['variantId' => (string) $this->variant->id, 'mrp' => 6000, 'price' => 5800, 'stock' => 1])
        ->assertUnprocessable();
    expect(Listing::query()->where('store_id', $this->store->id)->where('product_variant_id', $this->variant->id)->count())->toBe(1);

    // A picker has no catalogue permission
    $picker = staffMember($this->store, StoreStaffRole::Picker);
    $this->withToken(staffToken($picker))->postJson('/api/v1/seller/listings', ['variantId' => (string) $this->variant->id, 'mrp' => 6000, 'price' => 5800, 'stock' => 1])
        ->assertForbidden();
});

test('a product still waiting for QC can be listed by another merchant while a rejected one cannot', function () {
    $this->product->update(['qc_status' => ProductQcStatus::QcPending]);

    $this->withToken($this->owner)->postJson('/api/v1/seller/listings', ['variantId' => (string) $this->variant->id, 'mrp' => 6000, 'price' => 5800, 'stock' => 3])
        ->assertCreated()
        ->assertJsonPath('data.qcStatus', 'qc_pending');

    $this->product->update(['qc_status' => ProductQcStatus::Rejected]);

    $this->withToken($this->owner)->postJson('/api/v1/seller/listings', ['variantId' => (string) $this->variant->id, 'mrp' => 6000, 'price' => 5800, 'stock' => 3])
        ->assertUnprocessable()->assertJsonPath('error.fields.variantId.0', 'This product is not available to list.');
});

test('onboarding says where the account stands', function () {
    $this->withToken($this->owner)->getJson('/api/v1/seller/onboarding')->assertOk()
        ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.canWork', true)->assertJsonPath('data.storeCount', 1);

    $rejected = SellerProfile::factory()->rejected('PAN does not match')->create();
    $this->withToken(staffToken($rejected->user))->getJson('/api/v1/seller/onboarding')->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.rejectionReason', 'PAN does not match')
        ->assertJsonPath('data.canWork', false)
        ->assertJsonPath('data.webUrl', route('seller.apply'));
    $this->getJson('/api/v1/seller/orders')->assertForbidden();

    // Approved, but no store set up yet
    $noStore = SellerProfile::factory()->approved()->create();
    Store::withoutGlobalScopes()->where('merchant_id', $noStore->id)->delete();
    $this->withToken(staffToken($noStore->user))->getJson('/api/v1/seller/onboarding')->assertOk()
        ->assertJsonPath('data.canWork', false)->assertJsonPath('data.storeCount', 0);

    $manager = staffMember($this->store, StoreStaffRole::Manager);
    $this->withToken(staffToken($manager))->getJson('/api/v1/seller/onboarding')->assertOk()
        ->assertJsonPath('data.status', 'staff')->assertJsonPath('data.canWork', true);
});

test('the owner sees payouts read-only; managers do not', function () {
    $order = appTestOrder(User::factory()->create(), $this->merchant, 'delivered', number: 'SP-PAY1', store: $this->store);
    SellerOrderSettlement::create([
        'seller_order_id' => "app:{$order->id}:{$this->merchant->id}",
        'order_id' => (string) $order->id,
        'seller_profile_id' => $this->merchant->id,
        'gross_amount' => 50000,
        'total_deductions' => 6000,
        'net_payout' => 44000,
        'claimable_credits' => 0,
        'status' => SettlementStatus::OnHold,
        'hold_until' => now()->addDay(),
    ]);

    $this->withToken($this->owner)->getJson('/api/v1/seller/payouts')->assertOk()
        ->assertJsonStructure(['data' => ['balance' => ['onHold', 'eligible', 'inPayout', 'lifetimePaid', 'carriedNegative'], 'settlements', 'payouts', 'webUrl']])
        ->assertJsonPath('data.settlements.0.orderNumber', 'SP-PAY1')
        ->assertJsonPath('data.settlements.0.net', 44000)
        ->assertJsonPath('data.settlements.0.status', 'on_hold');

    $manager = staffMember($this->store, StoreStaffRole::Manager);
    $this->withToken(staffToken($manager))->getJson('/api/v1/seller/payouts')->assertForbidden();
});

test('a suspended owner still signs in and sees the suspended status', function () {
    $this->merchant->update(['status' => SellerStatus::Suspended]);

    $this->withToken($this->owner)->getJson('/api/v1/seller/onboarding')->assertOk()->assertJsonPath('data.status', 'suspended');
});
