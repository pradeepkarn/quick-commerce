<?php

use App\Checkout\Models\CheckoutIntent;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CustomerAddress;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Orders\Models\Order;
use App\Payments\Models\PaymentSetting;
use App\Payments\Services\PaymentSettingsService;
use App\Services\UpidGenerator;
use App\Shipping\Contracts\CarrierManagerInterface;
use App\Shipping\Contracts\DeliveryServiceabilityLookupInterface;
use App\Shipping\Drivers\FakeCarrierDriver;
use App\Shipping\DTOs\ServiceabilityResultDto;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Livewire;

class RecordingCarrierDriver extends FakeCarrierDriver
{
    /** @var list<array{0: string, 1: string|null}> */
    public array $checks = [];

    public bool $failNext = false;

    public function checkServiceability(string $pincode, ?string $pickupPincode = null): ServiceabilityResultDto
    {
        $this->checks[] = [$pincode, $pickupPincode];

        if ($this->failNext) {
            $this->failNext = false;

            throw new RuntimeException('Carrier login failed');
        }

        return parent::checkServiceability($pincode, $pickupPincode);
    }
}

beforeEach(function () {
    Cache::flush();
    config(['shipping.default' => 'fake']);
    $this->carrier = new RecordingCarrierDriver;
    $manager = app(CarrierManagerInterface::class);
    $manager->setDriverInstance('fake', $this->carrier);
    $manager->setActiveDriver('fake');
});

/**
 * A Faridabad seller (pickup 121003), one listing, and a Delhi customer (110011) at checkout.
 *
 * @return array{customer: User, address: CustomerAddress, intent: CheckoutIntent}
 */
function deliveryCheckoutSetup(): array
{
    $brand = Brand::create(['name' => 'Lamps', 'slug' => 'lamps-'.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'Decor', 'slug' => 'decor-'.uniqid()]);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'Lamps', 'slug' => 'lamps-v-'.uniqid(), 'hsn_code' => '9405', 'gst_rate' => 18.0]);
    $seller = SellerProfile::factory()->create([
        'user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved, 'store_name' => 'Origin Items',
        'pickup_state' => 'Haryana', 'pickup_postal_code' => '121003',
    ]);
    $product = Product::create(['vertical_id' => $vert->id, 'brand_id' => $brand->id, 'title' => 'Moon Lamp', 'slug' => 'moon-lamp-'.uniqid(), 'description' => 'Lamp', 'qc_status' => ProductQcStatus::Approved]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'attribute_snapshot' => [], 'qc_status' => VariantQcStatus::Approved]);
    $listing = Listing::create(['seller_profile_id' => $seller->id, 'product_variant_id' => $variant->id, 'sku' => 'SKU-'.uniqid(), 'mrp' => 200000, 'selling_price' => 99900, 'stock' => 10, 'status' => ListingStatus::Active]);

    $customer = User::factory()->create();
    $address = CustomerAddress::create([
        'user_id' => $customer->id, 'name' => 'Neha S', 'phone' => '9876543210', 'pincode' => '110011', 'locality' => 'Central',
        'address_line' => 'House 5', 'city' => 'New Delhi', 'state' => 'Delhi', 'type' => 'home', 'is_default' => true,
    ]);

    $intent = CheckoutIntent::create([
        'id' => (string) Str::ulid(), 'user_id' => $customer->id, 'source' => 'cart',
        'lines' => [['listing_id' => $listing->id, 'qty' => 1]], 'status' => 'pending', 'expires_at' => now()->addMinutes(30),
    ]);

    return compact('customer', 'address', 'intent');
}

function enableOnlinePayments(): void
{
    config([
        'payments.gateways.razorpay.test.key_id' => 'rzp_test_key',
        'payments.gateways.razorpay.test.key_secret' => 'secret',
        'payments.gateways.razorpay.webhook_secret' => 'whsec',
    ]);
    PaymentSetting::create(['cod_enabled' => true, 'online_enabled' => true, 'online_gateway' => 'razorpay', 'mode' => 'test', 'pending_expiry_minutes' => 30]);
    Cache::forget(PaymentSettingsService::CACHE_KEY);
}

test('checkout asks the carrier about each package from its seller\'s pickup pincode', function () {
    $ctx = deliveryCheckoutSetup();
    $this->actingAs($ctx['customer']);

    Livewire::test('pages::storefront.checkout-summary', ['intent' => $ctx['intent']->id])
        ->set('selectedAddressId', $ctx['address']->id)
        ->assertSee('CONFIRM ORDER (Cash on Delivery)');

    expect($this->carrier->checks)->toContain(['110011', '121003']);
});

test('an address the carrier cannot reach blocks the order for every payment method', function () {
    enableOnlinePayments();
    $ctx = deliveryCheckoutSetup();
    $this->carrier->serviceabilityMap['110011'] = new ServiceabilityResultDto(serviceable: false, codAvailable: false, maxCodAmountPaise: 0);
    $this->actingAs($ctx['customer']);

    Livewire::test('pages::storefront.checkout-summary', ['intent' => $ctx['intent']->id])
        ->set('selectedAddressId', $ctx['address']->id)
        ->assertSee("We can't deliver to this address yet", false)
        ->assertSee("Delivery is unavailable to pincode 110011 for package from 'Origin Items'")
        ->assertDontSee('Cash on Delivery unavailable')
        ->assertDontSee('CONTINUE TO PAYMENT')
        ->assertSee('Payment Unavailable')
        ->set('paymentMethod', 'online')
        ->call('confirmOrder')
        ->assertNoRedirect();

    expect(Order::count())->toBe(0);
});

test('when only COD is unavailable at the pincode, online payment is still offered', function () {
    enableOnlinePayments();
    $ctx = deliveryCheckoutSetup();
    $this->carrier->serviceabilityMap['110011'] = new ServiceabilityResultDto(serviceable: true, codAvailable: false, maxCodAmountPaise: 0);
    $this->actingAs($ctx['customer']);

    Livewire::test('pages::storefront.checkout-summary', ['intent' => $ctx['intent']->id])
        ->set('selectedAddressId', $ctx['address']->id)
        ->assertSee('Cash on Delivery unavailable')
        ->assertSee('CONTINUE TO PAYMENT')
        ->assertDontSee("We can't deliver to this address yet", false);
});

test('a failed carrier check lets the order through and is retried after a few minutes, not hours', function () {
    $lookup = app(DeliveryServiceabilityLookupInterface::class);
    $this->carrier->failNext = true;

    expect($lookup->checkPincodeServiceability('110011', '121003')->serviceable)->toBeTrue();
    $lookup->checkPincodeServiceability('110011', '121003');
    expect($this->carrier->checks)->toHaveCount(1); // briefly cached

    $this->travel(6)->minutes();
    $lookup->checkPincodeServiceability('110011', '121003');
    expect($this->carrier->checks)->toHaveCount(2);

    // A real answer is kept for hours
    $this->travel(2)->hours();
    $lookup->checkPincodeServiceability('110011', '121003');
    expect($this->carrier->checks)->toHaveCount(2);
});
