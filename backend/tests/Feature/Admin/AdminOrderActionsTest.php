<?php

use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CustomerAddress;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Orders\Contracts\CustomerRefundServiceInterface;
use App\Orders\DTOs\CustomerRefundDto;
use App\Orders\DTOs\PlaceOrderData;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Enums\RefundStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\Order;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Orders\Services\OrderService;
use App\Services\AdminOrderActions;
use App\Services\AdminOrderDeletion;
use App\Services\UpidGenerator;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Artisan::call('permissions:sync');
});

function orderActionsAdmin(array $permissions): Admin
{
    $admin = Admin::factory()->create();
    $role = Role::create(['name' => 'Role_'.uniqid(), 'guard_name' => 'admin']);
    $role->syncPermissions($permissions);
    $admin->assignRole($role);

    return $admin;
}

/** @return array{order: Order, customer: User, seller: SellerProfile, listing: Listing} */
function orderActionsPlaceOrder(): array
{
    $customer = User::factory()->create();
    $address = CustomerAddress::create([
        'user_id' => $customer->id, 'name' => 'Asha', 'phone' => '9876543210', 'address_line' => '1 Lane',
        'locality' => 'Area', 'city' => 'Pune', 'state' => 'Maharashtra', 'pincode' => '411001', 'type' => 'home', 'is_default' => true,
    ]);
    $brand = Brand::create(['name' => 'B'.uniqid(), 'slug' => 'b-'.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'C'.uniqid(), 'slug' => 'c-'.uniqid()]);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'V', 'slug' => 'v-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 18.0]);
    $seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved, 'pickup_state' => 'Maharashtra']);
    $product = Product::create(['vertical_id' => $vert->id, 'brand_id' => $brand->id, 'title' => 'Lamp', 'slug' => 'lamp-'.uniqid(), 'description' => 'x', 'qc_status' => ProductQcStatus::Approved]);
    $variant = ProductVariant::create([
        'product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => ['color' => 'Red'],
        'attribute_snapshot' => ['color' => ['value' => 'Red', 'label' => 'Red']], 'qc_status' => VariantQcStatus::Approved,
    ]);
    $listing = Listing::create([
        'seller_profile_id' => $seller->id, 'product_variant_id' => $variant->id, 'sku' => 'SKU-'.uniqid(),
        'mrp' => 150000, 'selling_price' => 100000, 'stock' => 10, 'status' => ListingStatus::Active,
    ]);

    $order = app(OrderService::class)->place(new PlaceOrderData(
        userId: $customer->id,
        addressId: $address->id,
        paymentMethod: 'cash_on_delivery',
        lines: [['listing_id' => $listing->id, 'qty' => 2]],
        expectedTotal: 200000,
        idempotencyKey: (string) Str::ulid(),
    ));

    return ['order' => $order, 'customer' => $customer, 'seller' => $seller, 'listing' => $listing];
}

function orderActionsMarkPaidOnline(Order $order): void
{
    Order::includingHiddenOrders()->whereKey($order->id)->update(['payment_method' => PaymentMethod::Online->value, 'payment_status' => PaymentStatus::Completed->value]);
}

test('admin cancels a COD order at any stage: stock comes back once, no refund', function () {
    $ctx = orderActionsPlaceOrder();
    $admin = orderActionsAdmin([AdminPermissions::ORDERS_VIEW, AdminPermissions::ORDERS_MANAGE]);
    expect($ctx['listing']->fresh()->stock)->toBe(8);

    $this->mock(CustomerRefundServiceInterface::class)->shouldNotReceive('createRefund');

    app(AdminOrderActions::class)->cancel($ctx['order'], $admin, 'Customer phoned to cancel');
    app(AdminOrderActions::class)->cancel($ctx['order']->fresh(), $admin, 'Again');

    expect($ctx['listing']->fresh()->stock)->toBe(10)
        ->and($ctx['order']->sellerOrders()->first()->status)->toBe(SellerOrderStatus::Cancelled);
});

test('admin cancel of a shipped package still works and warns to arrange the return', function () {
    $ctx = orderActionsPlaceOrder();
    $admin = orderActionsAdmin([AdminPermissions::ORDERS_MANAGE]);
    SellerOrder::where('order_id', $ctx['order']->id)->update(['status' => SellerOrderStatus::Shipped->value]);

    $warnings = app(AdminOrderActions::class)->cancel($ctx['order'], $admin, 'Lost parcel');

    expect($warnings)->not->toBeEmpty()
        ->and(implode(' ', $warnings))->toContain('Arrange its return')
        ->and($ctx['order']->sellerOrders()->first()->status)->toBe(SellerOrderStatus::Cancelled);
});

test('a paid online order is refunded through the gateway only when admin chooses it', function (string $choice, bool $refunds) {
    $ctx = orderActionsPlaceOrder();
    orderActionsMarkPaidOnline($ctx['order']);
    $admin = orderActionsAdmin([AdminPermissions::ORDERS_MANAGE]);

    $mock = $this->mock(CustomerRefundServiceInterface::class);
    $refunds
        ? $mock->shouldReceive('createRefund')->once()->andReturnUsing(fn ($type, $sourceId, $sellerOrderId) => new CustomerRefundDto('r1', $sellerOrderId, $type, $sourceId, 200000, RefundStatus::Pending, []))
        : $mock->shouldNotReceive('createRefund');

    app(AdminOrderActions::class)->cancel($ctx['order']->fresh(), $admin, 'Out of stock', $choice);

    expect($ctx['order']->sellerOrders()->first()->status)->toBe(SellerOrderStatus::Cancelled);
})->with([
    'gateway' => [AdminOrderActions::REFUND_GATEWAY, true],
    'outside' => [AdminOrderActions::REFUND_OUTSIDE, false],
    'none' => [AdminOrderActions::REFUND_NONE, false],
]);

test('a cancel needs a reason and a known refund choice', function () {
    $ctx = orderActionsPlaceOrder();
    $admin = orderActionsAdmin([AdminPermissions::ORDERS_MANAGE]);

    expect(fn () => app(AdminOrderActions::class)->cancel($ctx['order'], $admin, '  '))->toThrow(DomainException::class);
    expect(fn () => app(AdminOrderActions::class)->cancel($ctx['order'], $admin, 'Reason', 'cash'))->toThrow(DomainException::class);
});

test('a test order is cancelled without a refund and hidden from everyone but admin', function () {
    $ctx = orderActionsPlaceOrder();
    orderActionsMarkPaidOnline($ctx['order']);
    $admin = orderActionsAdmin([AdminPermissions::ORDERS_VIEW, AdminPermissions::ORDERS_MANAGE]);
    $this->mock(CustomerRefundServiceInterface::class)->shouldNotReceive('createRefund');

    app(AdminOrderActions::class)->markAsTest($ctx['order']->fresh(), $admin, 'Our own test');

    $orderId = $ctx['order']->id;
    expect(Order::whereKey($orderId)->exists())->toBeFalse()
        ->and(SellerOrder::where('order_id', $orderId)->exists())->toBeFalse()
        ->and(OrderItem::where('order_id', $orderId)->exists())->toBeFalse()
        ->and(SellerOrder::where('seller_profile_id', $ctx['seller']->id)->count())->toBe(0)
        ->and($ctx['customer']->orders()->count())->toBe(0)
        ->and(Order::includingHiddenOrders()->find($orderId)->admin_state)->toBe('test')
        ->and(SellerOrder::includingHiddenOrders()->where('order_id', $orderId)->first()->admin_state)->toBe('test')
        ->and($ctx['listing']->fresh()->stock)->toBe(10);

    // The customer's own list and page
    Livewire::actingAs($ctx['customer'])->test('pages::storefront.order-index')->assertDontSee($ctx['order']->order_number);
    $this->actingAs($ctx['customer'])->get(route('orders.show', $ctx['order']->order_number))
        ->assertNotFound()
        ->assertSee('Order not available');
});

test('archive hides the order without cancelling it, and restore brings it back', function () {
    $ctx = orderActionsPlaceOrder();
    $admin = orderActionsAdmin([AdminPermissions::ORDERS_MANAGE]);
    $actions = app(AdminOrderActions::class);

    $actions->archive($ctx['order'], $admin, 'Old record');
    expect(Order::whereKey($ctx['order']->id)->exists())->toBeFalse()
        ->and(SellerOrder::includingHiddenOrders()->where('order_id', $ctx['order']->id)->first()->status)->not->toBe(SellerOrderStatus::Cancelled);

    $actions->restore($ctx['order'], $admin);
    $order = Order::find($ctx['order']->id);
    expect($order)->not->toBeNull()
        ->and($order->admin_state)->toBeNull()
        ->and($order->admin_state_reason)->toBeNull()
        ->and(SellerOrder::where('order_id', $order->id)->count())->toBe(1);
});

test('admin list shows test and archived orders only under their own tabs', function () {
    $visible = orderActionsPlaceOrder()['order'];
    $test = orderActionsPlaceOrder()['order'];
    $archived = orderActionsPlaceOrder()['order'];
    $admin = orderActionsAdmin([AdminPermissions::ORDERS_VIEW, AdminPermissions::ORDERS_MANAGE]);
    app(AdminOrderActions::class)->markAsTest($test, $admin, 'Test');
    app(AdminOrderActions::class)->archive($archived, $admin, 'Old');

    $list = Livewire::actingAs($admin, 'admin')->test('pages::admin.orders-index');
    $list->assertSee($visible->order_number)->assertDontSee($test->order_number)->assertDontSee($archived->order_number);
    $list->set('status', 'test')->assertSee($test->order_number)->assertDontSee($visible->order_number)->assertDontSee($archived->order_number);
    $list->set('status', 'archived')->assertSee($archived->order_number)->assertDontSee($test->order_number);
});

test('admin order page opens a hidden order and runs the actions', function () {
    $ctx = orderActionsPlaceOrder();
    $admin = orderActionsAdmin([AdminPermissions::ORDERS_VIEW, AdminPermissions::ORDERS_MANAGE]);

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.orders-show', ['order' => $ctx['order']]);
    $page->call('openAction', 'archive')->set('actionReason', '')->call('runAction')->assertHasErrors('actionReason');
    $page->set('actionReason', 'Duplicate record')->call('runAction')->assertHasNoErrors();
    expect(Order::includingHiddenOrders()->find($ctx['order']->id)->admin_state)->toBe('archived');

    // Opened by its address, as admin does
    $this->actingAs($admin, 'admin')->get(route('admin.orders.show', $ctx['order']->id))
        ->assertOk()
        ->assertSee($ctx['order']->order_number)
        ->assertSee('Archived');

    Livewire::actingAs($admin, 'admin')->test('pages::admin.orders-show', ['order' => $ctx['order']])
        ->call('openAction', 'restore')->call('runAction');
    expect(Order::find($ctx['order']->id))->not->toBeNull();
});

test('admin without orders.manage cannot run the actions', function () {
    $ctx = orderActionsPlaceOrder();
    $admin = orderActionsAdmin([AdminPermissions::ORDERS_VIEW]);

    Livewire::actingAs($admin, 'admin')->test('pages::admin.orders-show', ['order' => $ctx['order']])
        ->call('openAction', 'cancel')
        ->assertForbidden();

    expect(SellerOrder::where('order_id', $ctx['order']->id)->first()->status)->not->toBe(SellerOrderStatus::Cancelled);
});

test('the seller order page of a hidden order says order not available', function () {
    $ctx = orderActionsPlaceOrder();
    $admin = orderActionsAdmin([AdminPermissions::ORDERS_MANAGE]);
    $sellerOrder = SellerOrder::where('order_id', $ctx['order']->id)->firstOrFail();
    app(AdminOrderActions::class)->archive($ctx['order'], $admin, 'Old');

    $this->actingAs($ctx['seller']->user)->get(route('seller.orders.show', $sellerOrder->id))
        ->assertNotFound()
        ->assertSee('Order not available');
});

// --- O2: permanent delete ---

function orderActionsSuperAdmin(): Admin
{
    $admin = Admin::factory()->create(['is_active' => true]);
    $admin->assignRole('Super Admin');

    return $admin;
}

test('a super admin deletes an order: its records go, stock comes back, the log keeps it, others stay', function () {
    $ctx = orderActionsPlaceOrder();
    $other = orderActionsPlaceOrder();
    $admin = orderActionsSuperAdmin();
    $order = $ctx['order'];
    $sellerOrderId = SellerOrder::where('order_id', $order->id)->value('id');
    $itemId = OrderItem::where('order_id', $order->id)->value('id');

    $ticketId = (string) Str::ulid();
    DB::table('support_tickets')->insert([
        'id' => $ticketId, 'ticket_number' => 'T-'.uniqid(), 'requester_type' => 'customer', 'user_id' => $ctx['customer']->id,
        'requester_name' => 'Asha', 'requester_email' => 'asha@example.com', 'category' => 'order', 'subject' => 'Where is it', 'status' => 'open', 'priority' => 'normal',
        'order_id' => $order->id, 'order_number' => $order->order_number, 'seller_order_id' => $sellerOrderId,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $removed = app(AdminOrderDeletion::class)->delete($order, $admin, $order->order_number, 'Test order before launch');

    expect(DB::table('orders')->where('id', $order->id)->exists())->toBeFalse()
        ->and(DB::table('seller_orders')->where('order_id', $order->id)->exists())->toBeFalse()
        ->and(DB::table('order_items')->where('id', $itemId)->exists())->toBeFalse()
        ->and(DB::table('order_status_histories')->where('seller_order_id', $sellerOrderId)->exists())->toBeFalse()
        ->and($removed)->toHaveKey('orders')
        ->and($ctx['listing']->fresh()->stock)->toBe(10)
        // the other order is untouched
        ->and(Order::find($other['order']->id))->not->toBeNull()
        ->and($other['listing']->fresh()->stock)->toBe(8);

    $ticket = DB::table('support_tickets')->find($ticketId);
    expect($ticket)->not->toBeNull()
        ->and($ticket->order_id)->toBeNull()
        ->and($ticket->order_number)->toBe($order->order_number);

    $log = DB::table('deleted_orders')->where('order_number', $order->order_number)->first();
    expect($log)->not->toBeNull()
        ->and($log->reason)->toBe('Test order before launch')
        ->and((int) $log->deleted_by_admin_id)->toBe($admin->id)
        ->and((int) $log->grand_total)->toBe(200000)
        ->and(json_decode($log->packages, true))->toHaveCount(1);

    $this->actingAs($ctx['customer'])->get(route('orders.show', $order->order_number))->assertNotFound()->assertSee('Order not available');
});

test('delete needs a super admin, the exact order number and a reason', function () {
    $ctx = orderActionsPlaceOrder();
    $deletion = app(AdminOrderDeletion::class);
    $manager = orderActionsAdmin([AdminPermissions::ORDERS_VIEW, AdminPermissions::ORDERS_MANAGE]);

    expect(fn () => $deletion->delete($ctx['order'], $manager, $ctx['order']->order_number, 'x'))->toThrow(DomainException::class, 'super admin');
    expect(fn () => $deletion->delete($ctx['order'], orderActionsSuperAdmin(), 'WRONG', 'x'))->toThrow(DomainException::class, 'order number');
    expect(fn () => $deletion->delete($ctx['order'], orderActionsSuperAdmin(), $ctx['order']->order_number, ' '))->toThrow(DomainException::class, 'reason');
    expect(Order::find($ctx['order']->id))->not->toBeNull();

    Livewire::actingAs($manager, 'admin')->test('pages::admin.orders-show', ['order' => $ctx['order']])
        ->assertDontSeeHtml('data-test="action-delete"')
        ->call('openDelete')
        ->assertForbidden();
});

test('an order the seller was already paid for in a payout cannot be deleted', function () {
    $ctx = orderActionsPlaceOrder();
    $sellerOrderId = SellerOrder::where('order_id', $ctx['order']->id)->value('id');
    DB::table('seller_ledger_entries')->insert([
        'seller_profile_id' => $ctx['seller']->id, 'seller_order_id' => $sellerOrderId, 'payout_id' => (string) Str::ulid(),
        'type' => 'credit', 'amount' => 100, 'description' => 'Sale', 'source_key' => 'k-'.uniqid(), 'created_at' => now(),
    ]);

    expect(fn () => app(AdminOrderDeletion::class)->delete($ctx['order'], orderActionsSuperAdmin(), $ctx['order']->order_number, 'Old'))
        ->toThrow(DomainException::class, 'Archive it instead');
    expect(Order::find($ctx['order']->id))->not->toBeNull();
});

test('a super admin deletes from the order page with the typed number', function () {
    $ctx = orderActionsPlaceOrder();
    $admin = orderActionsSuperAdmin();

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.orders-show', ['order' => $ctx['order']])
        ->assertSeeHtml('data-test="action-delete"')
        ->call('openDelete')
        ->assertSeeHtml('data-test="delete-panel"')
        ->set('deleteConfirm', 'NOPE')
        ->set('deleteReason', 'Test order')
        ->call('deleteOrder')
        ->assertHasErrors('deleteConfirm');
    expect(Order::find($ctx['order']->id))->not->toBeNull();

    $page->set('deleteConfirm', $ctx['order']->order_number)->call('deleteOrder')->assertRedirect(route('admin.orders.index'));
    expect(DB::table('orders')->where('id', $ctx['order']->id)->exists())->toBeFalse();
});
