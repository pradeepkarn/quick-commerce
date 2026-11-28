<?php

use App\Checkout\Models\CheckoutIntent;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CustomerAddress;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Orders\DTOs\PlaceOrderData;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Models\Order;
use App\Orders\Services\OrderService;
use App\Payments\Contracts\PaymentGatewayInterface;
use App\Payments\Enums\PaymentMode;
use App\Payments\Models\PaymentSetting;
use App\Payments\Services\PaymentGatewayManager;
use App\Payments\Services\PaymentSettingsService;
use App\Services\UpidGenerator;
use App\Support\AdminPermissions;
use App\Support\SchedulerHeartbeat;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

class PaymentsTestOnlineGateway implements PaymentGatewayInterface
{
    public static bool $configured = false;

    public function code(): string
    {
        return 'fakepay';
    }

    public function label(): string
    {
        return 'FakePay';
    }

    public function method(): PaymentMethod
    {
        return PaymentMethod::CashOnDelivery;
    }

    public function isOnline(): bool
    {
        return true;
    }

    public function isConfigured(PaymentMode $mode): bool
    {
        return self::$configured;
    }
}

beforeEach(function () {
    Artisan::call('permissions:sync');
    Cache::forget(PaymentSettingsService::CACHE_KEY);
    PaymentsTestOnlineGateway::$configured = false;
});

function paymentsAdmin(array $permissions = [AdminPermissions::PAYMENTS_MANAGE]): Admin
{
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('Payments '.uniqid(), 'admin');
    $role->givePermissionTo($permissions);
    $admin->assignRole($role);

    return $admin->fresh();
}

/**
 * One active listing at ₹1,499 and a customer with an address.
 *
 * @return array{listing: Listing, customer: User, address: CustomerAddress}
 */
function paymentsCheckoutSetup(): array
{
    $brand = Brand::create(['name' => 'PayToys', 'slug' => 'paytoys-'.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'Toys', 'slug' => 'toys-'.uniqid()]);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'Blocks', 'slug' => 'blocks-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 18.0]);
    $seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved, 'pickup_state' => 'Karnataka']);
    $product = Product::create(['vertical_id' => $vert->id, 'brand_id' => $brand->id, 'title' => 'Wooden Blocks', 'slug' => 'wooden-blocks-'.uniqid(), 'description' => 'Blocks', 'qc_status' => ProductQcStatus::Approved]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'attribute_snapshot' => [], 'qc_status' => VariantQcStatus::Approved]);
    $listing = Listing::create(['seller_profile_id' => $seller->id, 'product_variant_id' => $variant->id, 'sku' => 'SKU-'.uniqid(), 'mrp' => 200000, 'selling_price' => 149900, 'stock' => 10, 'status' => ListingStatus::Active]);

    $customer = User::factory()->create();
    $address = CustomerAddress::create([
        'user_id' => $customer->id, 'name' => 'Asha Rao', 'phone' => '9876543210', 'pincode' => '560001', 'locality' => 'MG Road',
        'address_line' => 'Flat 1', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'type' => 'home', 'is_default' => true,
    ]);

    return compact('listing', 'customer', 'address');
}

function paymentsPlaceData(array $ctx, string $method = 'cash_on_delivery'): PlaceOrderData
{
    return new PlaceOrderData(
        userId: $ctx['customer']->id,
        addressId: $ctx['address']->id,
        paymentMethod: $method,
        lines: [['listing_id' => $ctx['listing']->id, 'qty' => 1]],
        expectedTotal: 149900,
        idempotencyKey: (string) Str::ulid(),
    );
}

function paymentsSettingsInput(array $overrides = []): array
{
    return array_merge([
        'cod_enabled' => true,
        'cod_max_order_rupees' => null,
        'online_enabled' => false,
        'online_gateway' => null,
        'mode' => 'test',
        'pending_expiry_minutes' => 30,
    ], $overrides);
}

test('with no saved settings, Cash on Delivery is the only method and has no limit', function () {
    $options = app(PaymentSettingsService::class)->options(5_000_000_00);

    expect($options)->toHaveCount(1)
        ->and($options[0]->method)->toBe(PaymentMethod::CashOnDelivery)
        ->and($options[0]->available)->toBeTrue();
});

test('admin with payments.manage saves a COD limit, which is logged and used at once', function () {
    $admin = paymentsAdmin();
    $service = app(PaymentSettingsService::class);
    expect($service->options(149900)[0]->available)->toBeTrue();

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.payment-settings')
        ->set('cod_max_order_rupees', '1,000')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Payment settings saved');

    expect(PaymentSetting::query()->sole()->cod_max_order_paise)->toBe(100000);
    expect(AdminActivityLog::where('action', 'payments.settings_updated')->where('admin_id', $admin->id)->exists())->toBeTrue();

    $cod = $service->options(149900)[0];
    expect($cod->available)->toBeFalse()
        ->and($cod->reason)->toBe('Cash on Delivery is available on orders up to ₹1,000.');
    expect($service->options(100000)[0]->available)->toBeTrue();
});

test('a blank COD limit means no limit', function () {
    app(PaymentSettingsService::class)->update(paymentsSettingsInput(['cod_max_order_rupees' => 500]), paymentsAdmin());
    app(PaymentSettingsService::class)->update(paymentsSettingsInput(['cod_max_order_rupees' => null]), paymentsAdmin());

    expect(PaymentSetting::query()->sole()->cod_max_order_paise)->toBeNull();
});

test('at least one payment method must stay on', function () {
    Livewire::actingAs(paymentsAdmin(), 'admin')
        ->test('pages::admin.payment-settings')
        ->set('cod_enabled', false)
        ->call('save')
        ->assertHasErrors(['cod_enabled']);

    expect(PaymentSetting::query()->exists())->toBeFalse();
});

test('live mode is refused outside the live site', function () {
    Livewire::actingAs(paymentsAdmin(), 'admin')
        ->test('pages::admin.payment-settings')
        ->set('mode', 'live')
        ->call('save')
        ->assertHasErrors(['mode']);
});

test('online payments cannot be switched on without choosing a gateway', function () {
    expect(fn () => app(PaymentSettingsService::class)->update(paymentsSettingsInput(['online_enabled' => true]), paymentsAdmin()))
        ->toThrow(ValidationException::class);
});

test('online payments need the gateway keys for the chosen mode', function () {
    config(['payments.drivers.fakepay' => PaymentsTestOnlineGateway::class]);
    app()->forgetInstance(PaymentGatewayManager::class);
    app()->forgetInstance(PaymentSettingsService::class);

    $page = Livewire::actingAs(paymentsAdmin(), 'admin')
        ->test('pages::admin.payment-settings')
        ->assertSee('FakePay')
        ->assertSee('Not set')
        ->set('online_enabled', true)
        ->set('online_gateway', 'fakepay')
        ->call('save')
        ->assertHasErrors(['online_enabled']);

    expect(PaymentSetting::query()->exists())->toBeFalse();

    PaymentsTestOnlineGateway::$configured = true;
    $page->call('save')->assertHasNoErrors();

    $settings = app(PaymentSettingsService::class)->get();
    expect($settings->onlineEnabled)->toBeTrue()
        ->and($settings->onlineGateway)->toBe('fakepay');
});

test('the payment settings page needs payments.manage', function () {
    $this->actingAs(paymentsAdmin([AdminPermissions::ORDERS_VIEW]), 'admin')
        ->get(route('admin.payments.settings'))
        ->assertForbidden();

    $this->actingAs(paymentsAdmin(), 'admin')
        ->get(route('admin.payments.settings'))
        ->assertOk()
        ->assertSee('Razorpay');
});

test('the settings page shows whether the scheduler is running', function () {
    Cache::forget(SchedulerHeartbeat::CACHE_KEY);
    $admin = paymentsAdmin();

    Livewire::actingAs($admin, 'admin')->test('pages::admin.payment-settings')->assertSee('No run seen yet');

    SchedulerHeartbeat::beat();
    expect(SchedulerHeartbeat::isHealthy())->toBeTrue();
    Livewire::actingAs($admin, 'admin')->test('pages::admin.payment-settings')->assertSee('Running. Last ran');

    $this->travel(SchedulerHeartbeat::STALE_AFTER_MINUTES + 1)->minutes();
    expect(SchedulerHeartbeat::isHealthy())->toBeFalse();
});

test('placing an order over the COD limit is refused and nothing is created', function () {
    PaymentSetting::create(['cod_enabled' => true, 'cod_max_order_paise' => 100000, 'online_enabled' => false, 'mode' => 'test', 'pending_expiry_minutes' => 30]);
    $ctx = paymentsCheckoutSetup();

    expect(fn () => app(OrderService::class)->place(paymentsPlaceData($ctx)))
        ->toThrow(DomainException::class, 'Cash on Delivery is available on orders up to ₹1,000.');

    expect(Order::count())->toBe(0)
        ->and($ctx['listing']->fresh()->stock)->toBe(10);
});

test('placing a COD order is refused when COD is switched off', function () {
    PaymentSetting::create(['cod_enabled' => false, 'online_enabled' => false, 'mode' => 'test', 'pending_expiry_minutes' => 30]);
    $ctx = paymentsCheckoutSetup();

    expect(fn () => app(OrderService::class)->place(paymentsPlaceData($ctx)))
        ->toThrow(DomainException::class, 'Cash on Delivery is not available right now.');
});

test('an unknown payment method is refused', function () {
    $ctx = paymentsCheckoutSetup();

    expect(fn () => app(OrderService::class)->place(paymentsPlaceData($ctx, 'bitcoin')))
        ->toThrow(DomainException::class, 'Please choose a payment method.');
});

test('the order stores the payment method it was placed with', function () {
    $ctx = paymentsCheckoutSetup();

    $order = app(OrderService::class)->place(paymentsPlaceData($ctx));

    expect($order->fresh()->payment_method)->toBe(PaymentMethod::CashOnDelivery);
});

test('checkout shows COD as unavailable above the limit and does not place the order', function () {
    PaymentSetting::create(['cod_enabled' => true, 'cod_max_order_paise' => 100000, 'online_enabled' => false, 'mode' => 'test', 'pending_expiry_minutes' => 30]);
    $ctx = paymentsCheckoutSetup();
    $intent = CheckoutIntent::create([
        'id' => (string) Str::ulid(),
        'user_id' => $ctx['customer']->id,
        'source' => 'cart',
        'lines' => [['listing_id' => $ctx['listing']->id, 'qty' => 1]],
        'status' => 'pending',
        'expires_at' => now()->addMinutes(30),
    ]);

    $this->actingAs($ctx['customer']);

    Livewire::test('pages::storefront.checkout-summary', ['intent' => $intent->id])
        ->set('selectedAddressId', $ctx['address']->id)
        ->assertSee('Cash on Delivery unavailable')
        ->assertSee('Cash on Delivery is available on orders up to ₹1,000.')
        ->assertSee('Payment Unavailable')
        ->call('confirmOrder')
        ->assertNoRedirect();

    expect(Order::where('checkout_intent_id', $intent->id)->exists())->toBeFalse();
});

test('checkout offers COD within the limit and places the order', function () {
    PaymentSetting::create(['cod_enabled' => true, 'cod_max_order_paise' => 500000, 'online_enabled' => false, 'mode' => 'test', 'pending_expiry_minutes' => 30]);
    $ctx = paymentsCheckoutSetup();
    $intent = CheckoutIntent::create([
        'id' => (string) Str::ulid(),
        'user_id' => $ctx['customer']->id,
        'source' => 'cart',
        'lines' => [['listing_id' => $ctx['listing']->id, 'qty' => 1]],
        'status' => 'pending',
        'expires_at' => now()->addMinutes(30),
    ]);

    $this->actingAs($ctx['customer']);

    Livewire::test('pages::storefront.checkout-summary', ['intent' => $intent->id])
        ->set('selectedAddressId', $ctx['address']->id)
        ->assertSee('CONFIRM ORDER (Cash on Delivery)')
        ->call('confirmOrder')
        ->assertRedirect();

    expect(Order::where('checkout_intent_id', $intent->id)->sole()->payment_method)->toBe(PaymentMethod::CashOnDelivery);
});
