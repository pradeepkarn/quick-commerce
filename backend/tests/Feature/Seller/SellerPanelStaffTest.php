<?php

use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\StoreStaff;
use App\Models\User;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Tenancy\MerchantScope;
use Livewire\Livewire;

/** The seller web panel for store staff: same roles and isolation as the seller app, checked on every request. */
beforeEach(function () {
    $this->merchant = SellerProfile::factory()->approved()->create();
    $this->a = Store::factory()->create(['merchant_id' => $this->merchant->id, 'name' => 'A Market']);
    $this->b = Store::factory()->create(['merchant_id' => $this->merchant->id, 'name' => 'B Market']);
    $this->other = Store::factory()->create(['name' => 'Elsewhere Market']);
    $buyer = User::factory()->create();
    $this->orderA = appTestOrder($buyer, $this->merchant, 'accepted', number: 'SP-A-1', store: $this->a);
    $this->placedA = appTestOrder($buyer, $this->merchant, 'placed', number: 'SP-A-2', store: $this->a);
    $this->orderB = appTestOrder($buyer, $this->merchant, 'accepted', number: 'SP-B-1', store: $this->b);
    $this->orderOther = appTestOrder($buyer, SellerProfile::findOrFail($this->other->merchant_id), 'accepted', number: 'SP-X-1', store: $this->other);
});

function livewireCall($test, string $snapshot, string $method, array $params = [])
{
    return $test->postJson(Livewire::getUpdateUri(), liveStoreAction($snapshot, $method, params: $params), ['X-Livewire' => 'true']);
}

test('a manager works in their store: orders and products, but no owner pages', function () {
    $manager = staffMember($this->a, StoreStaffRole::Manager);
    $this->actingAs($manager);

    $this->get(route('seller.orders.index'))->assertOk()->assertSee('SP-A-1')->assertSee('SP-A-2')
        ->assertDontSee('SP-B-1')->assertDontSee('SP-X-1')->assertSee('A Market')->assertDontSee('Merchant Profile');
    $this->get(route('seller.products.index'))->assertOk();
    foreach (['seller.dashboard', 'seller.stores.index', 'seller.profile', 'seller.settings', 'seller.payments.index'] as $ownerPage) {
        $this->get(route($ownerPage))->assertRedirect(route('seller.apply'));
    }
    $this->get(route('seller.stores.staff', $this->a->id))->assertRedirect(route('seller.apply'));

    $page = liveStoreSnapshot($this->get(route('seller.orders.index'))->getContent());
    livewireCall($this, $page, 'advance', [$this->placedA->id])->assertOk();
    $this->assertDatabaseHas('customer_orders', ['id' => $this->placedA->id, 'status' => 'accepted']);
    livewireCall($this, $page, 'advance', [$this->orderB->id])->assertOk();
    $this->assertDatabaseHas('customer_orders', ['id' => $this->orderB->id, 'status' => 'accepted']);
});

test('a picker sees the queue without phone numbers, picks and packs, and cannot accept or touch products', function () {
    $picker = staffMember($this->a, StoreStaffRole::Picker);
    $phone = $this->orderA->address_snapshot['receiverPhone'] ?? null;
    $this->actingAs($picker);

    $html = $this->get(route('seller.orders.index'))->assertOk()->assertSee('SP-A-1')->assertDontSee('Mark accepted')->getContent();
    if ($phone) {
        expect($html)->not->toContain($phone);
    }
    $this->get(route('seller.products.index'))->assertForbidden();
    $this->get(route('seller.products.create'))->assertForbidden();

    $page = liveStoreSnapshot($html);
    livewireCall($this, $page, 'advance', [$this->placedA->id])->assertOk();
    livewireCall($this, $page, 'advance', [$this->orderA->id])->assertOk();
    $this->assertDatabaseHas('customer_orders', ['id' => $this->placedA->id, 'status' => 'placed']);
    $this->assertDatabaseHas('customer_orders', ['id' => $this->orderA->id, 'status' => 'picking']);
});

test('staff with several stores pick one, can only pick their own, and lose a store as soon as it is removed', function () {
    $person = staffMember($this->a, StoreStaffRole::Manager);
    $this->b->staff()->create(['user_id' => $person->id, 'role' => StoreStaffRole::Picker]);
    $this->actingAs($person);

    $this->get(route('seller.orders.index'))->assertRedirect(route('seller.stores.choose'));
    $this->get(route('seller.stores.choose'))->assertOk()->assertSee('A Market')->assertSee('B Market')->assertDontSee('Elsewhere Market');
    $this->post(route('seller.stores.select', $this->other->id))->assertNotFound();
    $this->post(route('seller.stores.select', $this->b->id))->assertRedirect(route('seller.orders.index'))
        ->assertSessionHas('seller_store_id', $this->b->id);
    $this->get(route('seller.orders.index'))->assertOk()->assertSee('SP-B-1')->assertDontSee('SP-A-1');
    $this->get(route('seller.products.index'))->assertForbidden(); // a picker in B

    // A page opened in B can't be replayed once they switch to A
    $page = liveStoreSnapshot($this->get(route('seller.orders.index'))->getContent());
    $this->post(route('seller.stores.select', $this->a->id));
    livewireCall($this, $page, 'advance', [$this->orderB->id])->assertConflict();
    $this->assertDatabaseHas('customer_orders', ['id' => $this->orderB->id, 'status' => 'accepted']);

    // Removed from A while working there: the next request drops the selection
    StoreStaff::withoutGlobalScope(MerchantScope::class)->where('store_id', $this->a->id)->where('user_id', $person->id)->delete();
    $this->get(route('seller.orders.index'))->assertOk()->assertSee('SP-B-1')->assertDontSee('SP-A-1');
    expect(session('seller_store_id'))->toBeNull();
});

test('the owner manages staff of their own stores only', function () {
    $person = User::factory()->create(['phone' => '9822223333', 'phone_verified_at' => now(), 'name' => 'Ravi']);
    $this->actingAs($this->merchant->user);

    $this->get(route('seller.stores.staff', $this->other->id))->assertNotFound();
    $page = liveStoreSnapshot($this->get(route('seller.stores.staff', $this->a->id))->assertOk()->getContent());
    $this->postJson(Livewire::getUpdateUri(), liveStoreAction($page, 'add', ['phone' => '9822223333', 'role' => 'manager']), ['X-Livewire' => 'true'])->assertOk();
    expect(StoreStaff::withoutGlobalScope(MerchantScope::class)->where('store_id', $this->a->id)->where('user_id', $person->id)->value('role'))
        ->toBe(StoreStaffRole::Manager);

    $page = liveStoreSnapshot($this->get(route('seller.stores.staff', $this->a->id))->assertOk()->assertSee('Ravi')->getContent());
    livewireCall($this, $page, 'remove', [$person->id])->assertOk();
    expect(StoreStaff::withoutGlobalScope(MerchantScope::class)->where('user_id', $person->id)->exists())->toBeFalse();

    // The owner's own orders page needs a store picked when there are several
    $this->get(route('seller.orders.index'))->assertRedirect(route('seller.stores.choose'));
    $this->post(route('seller.stores.select', $this->a->id));
    $this->get(route('seller.orders.index'))->assertOk()->assertSee('SP-A-1')->assertSee('Mark accepted');
});
