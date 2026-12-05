<?php

use App\Enums\SellerStatus;
use App\Models\Admin;
use App\Models\CustomerOrderInvoice;
use App\Models\Rider;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\CustomerApiTokenService;
use App\Settlements\Models\SellerOrderSettlement;
use Database\Seeders\FeeScheduleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// Admin -> Orders (app orders): the list, one order's page, and the team's actions on it.

beforeEach(function () {
    Artisan::call('permissions:sync');
    $this->seed(FeeScheduleSeeder::class);
    $this->admin = Admin::factory()->superAdmin()->create();
    $this->customer = User::factory()->create(['phone' => '9876555555']);
});

function ordersStaff(array $permissions): Admin
{
    $staff = Admin::factory()->create();
    $role = Role::findOrCreate('Orders '.implode('-', $permissions), 'admin');
    $role->syncPermissions($permissions);
    $staff->assignRole($role);

    return $staff;
}

test('the list and an order\'s page need orders.view; the old app-orders address redirects', function () {
    $order = appTestOrder($this->customer, null, 'accepted', 'SP-LIST1');

    $this->actingAs($this->admin, 'admin')->get(route('admin.orders.index'))->assertOk()->assertSee('SP-LIST1');
    $this->actingAs($this->admin, 'admin')->get(route('admin.orders.show', $order))->assertOk()->assertSee('SP-LIST1');
    $this->actingAs($this->admin, 'admin')->get('/admin/app-orders')->assertRedirect('/admin/orders');

    $nobody = Admin::factory()->create();
    $this->actingAs($nobody, 'admin')->get(route('admin.orders.index'))->assertForbidden();
    $this->actingAs($nobody, 'admin')->get(route('admin.orders.show', $order))->assertForbidden();
});

test('staff who can only view orders cannot move, assign or cancel them', function () {
    $order = appTestOrder($this->customer, null, 'accepted');
    $viewer = ordersStaff(['orders.view']);

    Livewire::actingAs($viewer, 'admin')->test('pages::admin.orders-index')->call('advanceStatus', $order->id, 'accepted')->assertForbidden();
    Livewire::actingAs($viewer, 'admin')->test('pages::admin.orders-show', ['order' => $order])->call('advance')->assertForbidden();
    Livewire::actingAs($viewer, 'admin')->test('pages::admin.orders-show', ['order' => $order])
        ->set('cancelReason', 'out_of_stock')->call('cancel')->assertForbidden();

    expect($order->fresh()->status)->toBe('accepted');
});

test('moving an order along records each step, and a stale page cannot move it twice', function () {
    $order = appTestOrder($this->customer, null, 'accepted');

    Livewire::actingAs($this->admin, 'admin')->test('pages::admin.orders-index')->call('advanceStatus', $order->id, 'accepted');
    expect($order->fresh()->status)->toBe('picking');

    // Clicked again from a page that still showed "accepted"
    Livewire::actingAs($this->admin, 'admin')->test('pages::admin.orders-index')
        ->call('advanceStatus', $order->id, 'accepted')->assertSee('The order has changed');
    expect($order->fresh()->status)->toBe('picking')
        ->and(collect($order->fresh()->timeline)->pluck('status')->all())->toBe(['picking']);
});

test('admin marking an order delivered settles the seller and issues the invoices, like the rider app', function () {
    $order = appTestOrder($this->customer, null, 'arriving');

    Livewire::actingAs($this->admin, 'admin')->test('pages::admin.orders-show', ['order' => $order])
        ->call('advance')->assertSee('Moved to delivered');

    $order->refresh();
    expect($order->status)->toBe('delivered')
        ->and($order->payment_status)->toBe('paid')
        ->and($order->delivered_at)->not->toBeNull()
        ->and(SellerOrderSettlement::where('order_id', $order->id)->count())->toBe(1)
        ->and(CustomerOrderInvoice::where('customer_order_id', $order->id)->where('kind', 'goods')->count())->toBe(1);
});

test('assigning one of our riders sends the order and shows it to the rider', function () {
    $order = appTestOrder($this->customer, null, 'packed');
    $riderUser = User::factory()->create(['phone' => '9876566666']);
    $rider = Rider::create(['user_id' => $riderUser->id, 'name' => 'Sonu', 'phone' => '9876566666', 'is_online' => true, 'is_active' => true]);

    Livewire::actingAs($this->admin, 'admin')->test('pages::admin.orders-show', ['order' => $order])
        ->call('assignDelivery')->assertSee('Choose a rider or Shadowfax')
        ->set('dispatchChoice', 'rider:'.$rider->id)->call('assignDelivery')->assertSee('Delivery assigned');

    $order->refresh();
    expect($order->status)->toBe('rider_assigned')
        ->and($order->delivery->rider_id)->toBe($rider->id)
        ->and($order->delivery->status)->toBe('assigned');
});

test('cancelling before pickup puts the stock back, frees the rider and refunds an online payment in full', function () {
    Http::fake(['api.razorpay.com/v1/payments/*/refund' => Http::response(['id' => 'rfnd_ADM1', 'amount' => 50000, 'status' => 'processed', 'payment_id' => 'pay_ADM1'])]);
    config(['payments.gateways.razorpay.test.key_id' => 'rzp_test_adm', 'payments.gateways.razorpay.test.key_secret' => 'adm_secret']);
    $order = appTestOrder($this->customer, null, 'rider_assigned');
    $order->forceFill(['payment_method' => 'upi', 'payment_status' => 'paid'])->save();
    $order->transactions()->create(['type' => 'charge', 'gateway' => 'razorpay', 'status' => 'captured', 'amount' => 50000,
        'gateway_order_id' => 'order_ADM1', 'gateway_payment_id' => 'pay_ADM1', 'meta' => ['payment_method' => 'upi', 'mode' => 'test']]);
    $order->delivery()->create(['provider' => 'own_rider', 'status' => 'assigned']);
    $stock = $order->items->first()->listing->stock;

    Livewire::actingAs($this->admin, 'admin')->test('pages::admin.orders-show', ['order' => $order])
        ->call('cancel')->assertSee('Choose why the order is cancelled')
        ->set('cancelReason', 'out_of_stock')->set('cancelNote', 'Milk ran out')->call('cancel')
        ->assertSee('refunded in full');

    $order->refresh();
    expect($order->status)->toBe('cancelled')
        ->and($order->cancel_reason_code)->toBe('out_of_stock')
        ->and($order->payment_status)->toBe('refunded')
        ->and($order->delivery->status)->toBe('cancelled')
        ->and($order->items->first()->listing->fresh()->stock)->toBe($stock + 1);
});

test('an order already out for delivery cannot be cancelled', function () {
    $order = appTestOrder($this->customer, null, 'picked_up');

    Livewire::actingAs($this->admin, 'admin')->test('pages::admin.orders-show', ['order' => $order])
        ->set('cancelReason', 'customer_request')->call('cancel')->assertSee('can no longer be cancelled');

    expect($order->fresh()->status)->toBe('picked_up');
});

test('the seller app cannot mark an arriving order delivered, while admin advancing to delivered settles the seller', function () {
    $seller = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $order = appTestOrder($this->customer, $seller, 'arriving');
    $token = app(CustomerApiTokenService::class)->issue($seller->user, 'Seller phone', 'seller')['plain'];

    $this->withToken($token)->withHeader('X-Store-Id', $order->store_id)
        ->postJson("/api/v1/seller/orders/{$order->id}/advance")->assertStatus(409);

    expect($order->fresh()->status)->toBe('arriving');

    Livewire::actingAs($this->admin, 'admin')->test('pages::admin.orders-show', ['order' => $order])
        ->call('advance')->assertHasNoErrors();

    expect($order->fresh()->status)->toBe('delivered')
        ->and(SellerOrderSettlement::where('order_id', $order->id)->count())->toBe(1);
});

test('an unpaid online order cannot be moved on or given a rider by admin', function () {
    $order = appTestOrder($this->customer, null, 'placed');
    $order->forceFill(['payment_method' => 'upi', 'payment_status' => 'pending'])->save();
    $riderUser = User::factory()->create(['phone' => '9876577777']);
    $rider = Rider::create(['user_id' => $riderUser->id, 'name' => 'Amit', 'phone' => '9876577777', 'is_online' => true, 'is_active' => true]);

    Livewire::actingAs($this->admin, 'admin')->test('pages::admin.orders-show', ['order' => $order])
        ->call('advance')->assertSee('not paid yet')
        ->set('dispatchChoice', 'rider:'.$rider->id)->call('assignDelivery')->assertSee('not paid yet');

    expect($order->fresh()->status)->toBe('placed')
        ->and($order->fresh()->delivery)->toBeNull();
});
