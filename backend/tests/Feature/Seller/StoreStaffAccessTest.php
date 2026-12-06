<?php

use App\Enums\SellerStatus;
use App\Models\Listing;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\User;
use App\Stores\Enums\StoreStaffRole;

beforeEach(function () {
    $this->merchant = SellerProfile::factory()->approved()->create();
    $this->storeA = Store::factory()->create(['merchant_id' => $this->merchant->id, 'name' => 'A Market']);
    $this->storeB = Store::factory()->create(['merchant_id' => $this->merchant->id, 'name' => 'B Market']);
    $this->other = Store::factory()->create(['name' => 'Other Merchant Market']);
    $this->buyer = User::factory()->create();
});

test('staff sign in to the seller app and see only their own stores with their role', function () {
    $manager = staffMember($this->storeA, StoreStaffRole::Manager);
    $this->storeB->staff()->create(['user_id' => $manager->id, 'role' => StoreStaffRole::Picker]);
    $nobody = User::factory()->create();

    $this->withToken(staffToken($manager))->getJson('/api/v1/seller/stores')->assertOk()
        ->assertExactJson(['data' => [
            ['id' => $this->storeA->id, 'name' => 'A Market', 'role' => 'manager', 'isOpen' => true],
            ['id' => $this->storeB->id, 'name' => 'B Market', 'role' => 'picker', 'isOpen' => true],
        ]]);
    $this->getJson('/api/v1/seller/me')->assertOk()->assertJsonPath('data.isSeller', true)->assertJsonPath('data.seller', null);

    // Several stores and none picked, or a store that isn't theirs: pick one first
    $this->getJson('/api/v1/seller/orders')->assertUnprocessable();
    $this->withHeader('X-Store-Id', $this->other->id)->getJson('/api/v1/seller/orders')->assertUnprocessable();

    // An account with no store and no merchant can't use the seller app
    $this->withToken(staffToken($nobody))->withHeader('X-Store-Id', '')->getJson('/api/v1/seller/stores')->assertForbidden();
});

test('managers run catalogue and orders in their store but not staff; pickers only pick and pack', function () {
    $manager = staffMember($this->storeA, StoreStaffRole::Manager);
    $picker = staffMember($this->storeA, StoreStaffRole::Picker);
    $placed = appTestOrder($this->buyer, $this->merchant, 'placed', store: $this->storeA);
    $accepted = appTestOrder($this->buyer, $this->merchant, 'accepted', store: $this->storeA);
    $elsewhere = appTestOrder($this->buyer, $this->merchant, 'accepted', store: $this->storeB);
    $listing = Listing::query()->where('store_id', $this->storeA->id)->firstOrFail();

    // Manager: assigned store only (single membership, so no header needed)
    $this->withToken(staffToken($manager));
    $this->getJson('/api/v1/seller/orders')->assertOk()->assertJsonCount(2, 'data');
    $this->postJson("/api/v1/seller/orders/{$elsewhere->id}/advance")->assertNotFound();
    $this->patchJson("/api/v1/seller/listings/{$listing->id}", ['stock' => 7])->assertOk();
    $this->postJson("/api/v1/seller/orders/{$placed->id}/advance")->assertOk()->assertJsonPath('data.status', 'accepted');
    $this->getJson("/api/v1/seller/stores/{$this->storeA->id}/staff")->assertForbidden();

    // Picker: no catalogue, no accepting, no customer phone or address
    $this->withToken(staffToken($picker));
    $this->patchJson("/api/v1/seller/listings/{$listing->id}", ['stock' => 1])->assertForbidden();
    $this->getJson('/api/v1/seller/products')->assertForbidden();
    $this->getJson('/api/v1/seller/dashboard')->assertForbidden();
    $list = $this->getJson('/api/v1/seller/orders')->assertOk();
    expect(collect($list->json('data'))->pluck('customerPhone')->unique()->all())->toBe([''])
        ->and(collect($list->json('data'))->pluck('addressLine')->unique()->all())->toBe(['']);
    $fresh = appTestOrder($this->buyer, $this->merchant, 'placed', store: $this->storeA);
    $this->postJson("/api/v1/seller/orders/{$fresh->id}/advance")->assertForbidden();
    $this->postJson("/api/v1/seller/orders/{$accepted->id}/advance")->assertOk()->assertJsonPath('data.status', 'picking');

    $this->assertDatabaseHas('listings', ['id' => $listing->id, 'stock' => 7]);
    $this->assertDatabaseHas('customer_orders', ['id' => $fresh->id, 'status' => 'placed']);
    $this->assertDatabaseHas('customer_orders', ['id' => $elsewhere->id, 'status' => 'accepted']);
});

test('the owner adds, changes and removes staff, and removal works on the very next request', function () {
    $owner = staffToken($this->merchant->user);
    $person = User::factory()->create(['phone' => '9811112222', 'phone_verified_at' => now()]);
    User::factory()->create(['phone' => '9811113333', 'phone_verified_at' => now(), 'is_active' => false]);

    $this->withToken($owner);
    $this->postJson("/api/v1/seller/stores/{$this->storeA->id}/staff", ['phone' => '9811112222', 'role' => 'owner'])->assertUnprocessable();
    $this->postJson("/api/v1/seller/stores/{$this->storeA->id}/staff", ['phone' => '9811113333', 'role' => 'picker'])->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');
    $this->postJson("/api/v1/seller/stores/{$this->other->id}/staff", ['phone' => '9811112222', 'role' => 'picker'])->assertNotFound();
    $this->postJson("/api/v1/seller/stores/{$this->storeA->id}/staff", ['phone' => '9811112222', 'role' => 'picker'])->assertCreated()
        ->assertJsonPath('data.role', 'picker');
    $this->postJson("/api/v1/seller/stores/{$this->storeA->id}/staff", ['phone' => '9811112222', 'role' => 'manager'])->assertCreated()
        ->assertJsonPath('data.role', 'manager');
    $this->getJson("/api/v1/seller/stores/{$this->storeA->id}/staff")->assertOk()->assertJsonCount(1, 'data');

    // A number new to us gets an account straight away; the person verifies it with the OTP at first sign-in
    $this->postJson("/api/v1/seller/stores/{$this->storeA->id}/staff", ['phone' => '9811114444', 'role' => 'picker'])->assertCreated();
    expect(User::query()->where('phone', '9811114444')->first())->not->toBeNull()
        ->phone_verified_at->toBeNull();
    $this->deleteJson("/api/v1/seller/stores/{$this->storeA->id}/staff/".User::query()->where('phone', '9811114444')->value('id'))->assertNoContent();

    $staff = staffToken($person);
    $this->withToken($staff)->getJson('/api/v1/seller/orders')->assertOk();

    $this->withToken($owner)->deleteJson("/api/v1/seller/stores/{$this->storeA->id}/staff/{$this->merchant->user_id}")->assertNotFound();
    $this->deleteJson("/api/v1/seller/stores/{$this->storeA->id}/staff/{$person->id}")->assertNoContent();

    // Same token, next request: no store left, so the seller app is closed to them
    $this->withToken($staff)->getJson('/api/v1/seller/orders')->assertForbidden();
});

test('staff of an archived store lose access; a suspended merchant can only finish accepted orders', function () {
    $manager = staffMember($this->storeA, StoreStaffRole::Manager);
    $token = staffToken($manager);
    $this->withToken($token)->getJson('/api/v1/seller/orders')->assertOk();

    $this->storeA->forceFill(['archived_at' => now()])->save();
    $this->withToken($token)->getJson('/api/v1/seller/orders')->assertForbidden();
    $this->storeA->forceFill(['archived_at' => null])->save();

    $accepted = appTestOrder($this->buyer, $this->merchant, 'accepted', store: $this->storeA);
    $placed = appTestOrder($this->buyer, $this->merchant, 'placed', store: $this->storeA);
    $listing = Listing::query()->where('store_id', $this->storeA->id)->firstOrFail();
    $this->merchant->update(['status' => SellerStatus::Suspended]);

    foreach ([$token, staffToken($this->merchant->user)] as $who) {
        $this->withToken($who)->withHeader('X-Store-Id', $this->storeA->id);
        $this->getJson('/api/v1/seller/orders')->assertOk();
        $this->postJson("/api/v1/seller/orders/{$placed->id}/advance")->assertForbidden();
        $this->patchJson("/api/v1/seller/listings/{$listing->id}", ['stock' => 0])->assertForbidden();
        $this->getJson('/api/v1/seller/dashboard')->assertForbidden();
    }
    $this->getJson("/api/v1/seller/stores/{$this->storeA->id}/staff")->assertForbidden();
    $this->postJson("/api/v1/seller/orders/{$accepted->id}/advance")->assertOk()->assertJsonPath('data.status', 'picking');
    $this->assertDatabaseHas('customer_orders', ['id' => $placed->id, 'status' => 'placed']);

    // Rejected merchants are out entirely
    $this->merchant->update(['status' => SellerStatus::Rejected]);
    $this->withToken($token)->getJson('/api/v1/seller/stores')->assertForbidden();
});
