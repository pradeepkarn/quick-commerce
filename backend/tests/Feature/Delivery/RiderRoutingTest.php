<?php

use App\Delivery\DeliveryDispatcher;
use App\Models\CustomerApiToken;
use App\Models\CustomerOrder;
use App\Models\Rider;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\User;
use App\Orders\Services\OrderStateMachine;
use App\Services\CustomerApiTokenService;
use App\Stores\Enums\DeliveryMode;
use App\Stores\Enums\StoreStaffRole;

/** Phase 4: the order's snapshotted delivery mode decides which riders see it, may claim it, or get it assigned. */
function routingRider(?int $merchantId, string $phone): array
{
    $user = User::factory()->create(['phone' => $phone, 'phone_verified_at' => now()]);
    $rider = Rider::create(['user_id' => $user->id, 'merchant_id' => $merchantId, 'name' => "Rider {$phone}", 'phone' => $phone, 'is_active' => true, 'is_online' => true]);

    return [$rider, app(CustomerApiTokenService::class)->issue($user, 'Rider phone', CustomerApiToken::APP_RIDER)['plain']];
}

function routingOrder(SellerProfile $merchant, Store $store, DeliveryMode $mode, string $number, string $status = 'accepted'): CustomerOrder
{
    $order = appTestOrder(User::factory()->create(), $merchant, $status, number: $number, store: $store);
    $order->forceFill(['delivery_mode' => $mode->value, 'address_snapshot' => ['receiverName' => 'Asha', 'receiverPhone' => '9811100000', 'houseDetails' => 'Flat 7', 'area' => 'Sector 21', 'city' => 'Noida']])->save();

    return $order->refresh();
}

beforeEach(function () {
    $this->m1 = SellerProfile::factory()->approved()->create();
    $this->m2 = SellerProfile::factory()->approved()->create();
    $this->ownStore = Store::factory()->create(['merchant_id' => $this->m1->id, 'name' => 'Own Riders Mart', 'delivery_mode' => DeliveryMode::OwnRiders]);
    $this->sfxStore = Store::factory()->create(['merchant_id' => $this->m1->id, 'name' => 'Shadowfax Mart', 'delivery_mode' => DeliveryMode::Shadowfax]);
    $this->poolStore = Store::factory()->create(['merchant_id' => $this->m2->id, 'name' => 'Pool Mart']);

    $this->own = routingOrder($this->m1, $this->ownStore, DeliveryMode::OwnRiders, 'SP-OWN');
    $this->pool = routingOrder($this->m2, $this->poolStore, DeliveryMode::PlatformPool, 'SP-POOL');
    $this->sfx = routingOrder($this->m1, $this->sfxStore, DeliveryMode::Shadowfax, 'SP-SFX');

    [$this->platformRider, $this->platformToken] = routingRider(null, '9800000001');
    [$this->m1Rider, $this->m1Token] = routingRider($this->m1->id, '9800000002');
    [$this->m2Rider, $this->m2Token] = routingRider($this->m2->id, '9800000003');
});

test('each rider queue holds only the jobs its mode allows, with pickup and no customer details', function () {
    $this->withToken($this->platformToken)->getJson('/api/v1/rider/orders/available')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.orderNumber', 'SP-POOL')
        ->assertJsonPath('data.0.customerPhone', '')->assertJsonPath('data.0.addressLine', 'Sector 21, Noida')
        ->assertJsonPath('data.0.pickup.name', 'Pool Mart')
        ->assertJsonPath('data.0.pickup.addressLine', fn (string $line) => str_contains($line, (string) $this->poolStore->address_line1) && str_contains($line, (string) $this->poolStore->city));
    $this->withToken($this->m1Token)->getJson('/api/v1/rider/orders/available')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.orderNumber', 'SP-OWN');
    $this->withToken($this->m2Token)->getJson('/api/v1/rider/orders/available')->assertOk()->assertJsonCount(0, 'data');
});

test('claims are checked under the order lock: wrong queue is refused, and a second claim loses', function () {
    $this->withToken($this->platformToken)->postJson("/api/v1/rider/orders/{$this->own->id}/accept")->assertForbidden();
    $this->withToken($this->m2Token)->postJson("/api/v1/rider/orders/{$this->own->id}/accept")->assertForbidden();
    $this->withToken($this->m1Token)->postJson("/api/v1/rider/orders/{$this->sfx->id}/accept")->assertForbidden();

    $this->withToken($this->m1Token)->postJson("/api/v1/rider/orders/{$this->own->id}/accept")->assertOk()
        ->assertJsonPath('data.status', 'rider_assigned')->assertJsonPath('data.customerPhone', '9811100000');
    [, $secondToken] = routingRider($this->m1->id, '9800000004');
    $this->withToken($secondToken)->postJson("/api/v1/rider/orders/{$this->own->id}/accept")->assertStatus(409);

    $this->assertDatabaseHas('customer_order_deliveries', ['customer_order_id' => $this->own->id, 'rider_id' => $this->m1Rider->id]);
    $this->assertDatabaseMissing('customer_order_deliveries', ['customer_order_id' => $this->sfx->id]);
});

test('manual assignment follows the same rules, and Shadowfax only for Shadowfax stores while switched on', function () {
    $dispatcher = app(DeliveryDispatcher::class);
    expect(fn () => $dispatcher->dispatch($this->own, 'own_rider', $this->platformRider))->toThrow(DomainException::class)
        ->and(fn () => $dispatcher->dispatch($this->pool, 'own_rider', $this->m2Rider))->toThrow(DomainException::class)
        ->and(fn () => $dispatcher->dispatch($this->pool, 'shadowfax'))->toThrow(DomainException::class)
        ->and(fn () => $dispatcher->dispatch($this->sfx, 'shadowfax'))->toThrow(DomainException::class, 'Shadowfax is switched off.');

    config(['delivery.shadowfax.enabled' => true, 'delivery.shadowfax.mode' => 'live']);
    expect(fn () => $dispatcher->dispatch($this->sfx, 'shadowfax'))->toThrow(DomainException::class);

    config(['delivery.shadowfax.mode' => 'simulate']);
    expect($dispatcher->dispatch($this->sfx, 'shadowfax')->provider)->toBe('shadowfax')
        ->and($dispatcher->dispatch($this->pool, 'own_rider', $this->platformRider)->rider_id)->toBe($this->platformRider->id);
    $this->assertDatabaseCount('customer_order_deliveries', 2);
});

test('a Shadowfax store hands packed orders to Shadowfax only while it is switched on', function () {
    $machine = app(OrderStateMachine::class);
    $machine->transition($this->sfx, 'picking', OrderStateMachine::ACTOR_SELLER);
    $machine->transition($this->sfx->refresh(), 'packed', OrderStateMachine::ACTOR_SELLER);
    $this->assertDatabaseMissing('customer_order_deliveries', ['customer_order_id' => $this->sfx->id]);

    $second = routingOrder($this->m1, $this->sfxStore, DeliveryMode::Shadowfax, 'SP-SFX-2', 'picking');
    config(['delivery.shadowfax.enabled' => true]);
    $machine->transition($second, 'packed', OrderStateMachine::ACTOR_SELLER);
    $this->assertDatabaseHas('customer_order_deliveries', ['customer_order_id' => $second->id, 'provider' => 'shadowfax', 'rider_id' => null]);

    foreach ([$this->platformToken, $this->m1Token, $this->m2Token] as $token) {
        expect(collect($this->withToken($token)->getJson('/api/v1/rider/orders/available')->json('data'))->pluck('orderNumber'))
            ->not->toContain('SP-SFX')->not->toContain('SP-SFX-2');
    }
});

test('the owner adds and stops their own riders; staff and other merchants cannot', function () {
    $person = User::factory()->create(['phone' => '9877700001', 'phone_verified_at' => now(), 'name' => 'Vikram']);
    $owner = staffToken($this->m1->user);

    $this->withToken($owner)->postJson('/api/v1/seller/riders', ['phone' => '9800000001'])->assertUnprocessable()
        ->assertJsonPath('error.fields.phone.0', 'This person already rides for someone else.');
    $riderId = $this->postJson('/api/v1/seller/riders', ['phone' => '9877700001'])->assertCreated()
        ->assertJsonPath('data.name', 'Vikram')->assertJsonPath('data.isActive', true)->json('data.id');
    $this->getJson('/api/v1/seller/riders')->assertOk()->assertJsonCount(2, 'data');

    // A new number gets an account and a rider profile, so they can sign in to the rider app with the OTP
    $this->postJson('/api/v1/seller/riders', ['phone' => '9877700009', 'vehicleType' => 'scooter'])->assertCreated()
        ->assertJsonPath('data.name', 'Rider 0009')->assertJsonPath('data.vehicleType', 'scooter');
    expect(User::query()->where('phone', '9877700009')->first()?->isRider())->toBeTrue();
    $this->getJson('/api/v1/seller/riders')->assertOk()->assertJsonCount(3, 'data');

    $riderToken = app(CustomerApiTokenService::class)->issue($person, 'Rider phone', CustomerApiToken::APP_RIDER)['plain'];
    $this->withToken($riderToken)->getJson('/api/v1/rider/orders/available')->assertOk()->assertJsonPath('data.0.orderNumber', 'SP-OWN');

    $manager = staffMember($this->ownStore, StoreStaffRole::Manager);
    $this->withToken(staffToken($manager))->getJson('/api/v1/seller/riders')->assertForbidden();
    $this->withToken(staffToken($this->m2->user))->deleteJson("/api/v1/seller/riders/{$riderId}")->assertNotFound();

    $this->withToken($owner)->deleteJson("/api/v1/seller/riders/{$riderId}")->assertNoContent();
    $this->withToken($riderToken)->getJson('/api/v1/rider/orders/available')->assertForbidden();
    $this->assertDatabaseHas('riders', ['id' => $riderId, 'merchant_id' => $this->m1->id, 'is_active' => false]);
});
