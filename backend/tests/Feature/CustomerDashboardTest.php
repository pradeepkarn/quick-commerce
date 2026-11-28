<?php

use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Helpdesk\Enums\TicketCategory;
use App\Helpdesk\Enums\TicketStatus;
use App\Helpdesk\Services\HelpdeskService;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CustomerAddress;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Orders\DTOs\PlaceOrderData;
use App\Orders\Enums\OrderStatus;
use App\Orders\Models\Order;
use App\Orders\Services\OrderService;
use App\Services\UpidGenerator;
use Illuminate\Support\Str;

/**
 * A customer with one cash-on-delivery order for "Starry Robot".
 *
 * @return array{customer: User, order: Order}
 */
function customerWithOneOrder(): array
{
    $brand = Brand::create(['name' => 'DashBrand', 'slug' => 'dashbrand-'.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'Toys', 'slug' => 'toys-'.uniqid()]);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'Robots', 'slug' => 'robots-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 18.0]);

    $seller = SellerProfile::factory()->create([
        'user_id' => User::factory()->create()->id,
        'status' => SellerStatus::Approved,
        'store_name' => 'Dash Toys',
        'gstin' => '27DASHT1111A1Z1',
        'pickup_state' => 'Maharashtra',
    ]);

    $product = Product::create([
        'vertical_id' => $vert->id,
        'brand_id' => $brand->id,
        'title' => 'Starry Robot',
        'slug' => 'starry-robot-'.uniqid(),
        'description' => 'A robot',
        'qc_status' => ProductQcStatus::Approved,
    ]);
    ProductImage::create(['product_id' => $product->id, 'path' => 'products/robot.jpg', 'is_primary' => true, 'status' => ProductImageStatus::Live, 'sort_order' => 1]);
    $variant = ProductVariant::create([
        'product_id' => $product->id,
        'upid' => UpidGenerator::generate(),
        'variant_attributes' => ['color' => 'Blue'],
        'attribute_snapshot' => ['color' => ['value' => 'Blue', 'label' => 'Blue']],
        'qc_status' => VariantQcStatus::Approved,
    ]);
    $listing = Listing::create([
        'seller_profile_id' => $seller->id,
        'product_variant_id' => $variant->id,
        'sku' => 'SKU-STARRY-'.uniqid(),
        'mrp' => 150000,
        'selling_price' => 99900,
        'stock' => 10,
        'status' => ListingStatus::Active,
    ]);

    $customer = User::factory()->create(['name' => 'Meera Shah']);
    $address = CustomerAddress::create([
        'user_id' => $customer->id,
        'name' => 'Meera Shah',
        'phone' => '9822001133',
        'pincode' => '400050',
        'locality' => 'Bandra',
        'address_line' => '12 Hill Road',
        'city' => 'Mumbai',
        'state' => 'Maharashtra',
        'type' => 'home',
        'is_default' => true,
    ]);

    $order = app(OrderService::class)->place(new PlaceOrderData(
        userId: $customer->id,
        addressId: $address->id,
        paymentMethod: 'cash_on_delivery',
        lines: [['listing_id' => $listing->id, 'qty' => 1]],
        expectedTotal: 99900,
        idempotencyKey: (string) Str::ulid(),
        source: 'cart',
    ));

    return ['customer' => $customer, 'order' => $order];
}

test('a new customer sees a greeting, an empty orders message and shortcuts', function () {
    $user = User::factory()->create(['name' => 'Ravi Kumar']);

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Hi, Ravi!')
        ->assertSee('No orders yet')
        ->assertSee('Shortcuts')
        ->assertSee(route('addresses.index'))
        ->assertSee(route('support.index'))
        ->assertDontSee('Needs your attention');
});

test('recent orders and counts show the customer\'s own orders only', function () {
    ['customer' => $customer, 'order' => $order] = customerWithOneOrder();

    $this->actingAs($customer)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Recent orders')
        ->assertSee('Starry Robot')
        ->assertSee($order->order_number)
        ->assertSee(route('orders.show', ['order' => $order->order_number]))
        ->assertDontSee('No orders yet');

    // Someone else sees none of it
    $this->actingAs(User::factory()->create())->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee($order->order_number)
        ->assertSee('No orders yet');
});

test('an unpaid order asks the customer to pay', function () {
    ['customer' => $customer, 'order' => $order] = customerWithOneOrder();
    $order->forceFill(['status' => OrderStatus::PendingPayment])->save();

    $this->actingAs($customer)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Needs your attention')
        ->assertSee('Payment not completed for order '.$order->order_number)
        ->assertSee(route('orders.pay', ['order' => $order->order_number]));
});

test('a support reply waiting for the customer is listed', function () {
    $user = User::factory()->create();
    $ticket = app(HelpdeskService::class)->openCustomerTicket(
        user: $user,
        category: TicketCategory::Account,
        subject: 'Cannot change my phone number',
        body: 'The settings page does not let me change my phone number.',
    );
    $ticket->forceFill(['status' => TicketStatus::Pending, 'requester_unread' => true])->save();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Support replied: Cannot change my phone number')
        ->assertSee(route('support.show', ['ticket' => $ticket->ticket_number]));
});
