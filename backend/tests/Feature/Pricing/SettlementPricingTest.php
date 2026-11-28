<?php

use App\Catalog\Models\SellerProductDeclaration;
use App\Delivery\DeliveryChargeCalculator;
use App\Delivery\Models\DeliveryChargeSetting;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Fees\Models\FeeClosingSlab;
use App\Fees\Models\FeeCommissionSlab;
use App\Fees\Models\FeeSchedule;
use App\Fees\Models\FeeShippingSlab;
use App\Fees\Models\OrderItemFeeSnapshot;
use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakersServiceProvider;
use App\Makers\Models\Maker;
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
use App\Orders\DTOs\PlaceOrderData;
use App\Orders\Models\CreditNote;
use App\Orders\Models\Order;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Orders\Services\OrderService;
use App\Pricing\ListingPricer;
use App\Pricing\Models\ListingPriceChange;
use App\Pricing\SettlementPriceCalculator;
use App\Settlements\Models\SellerOrderSettlement;
use App\Shared\Enums\FeeScheduleStatus;
use App\Shipping\Contracts\BoxShippingEstimatorInterface;
use App\Shipping\Contracts\ShippingRateSourceInterface;
use App\Shipping\Services\EkartRateSource;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// docs/prompts/settlement-pricing.md (F1)

beforeEach(function () {
    // The two Ekart plans as set up today: Flat ₹90 up to 2 kg + ₹35/kg; Tiered by zone, first 500 g + each 500 g
    config()->set('shipping.ekart_accounts', [
        'flat' => ['label' => 'Flat', 'pricing' => ['type' => 'flat', 'base_paise' => 9000, 'base_up_to_grams' => 2000, 'extra_paise' => 3500, 'extra_step_grams' => 1000, 'cod_fixed_paise' => 0, 'cod_percent' => 0, 'rto' => 'free']],
        'tiered' => ['label' => 'Tiered', 'pricing' => ['type' => 'zonal', 'first_grams' => 500, 'step_grams' => 500, 'zones' => [
            'local' => [2800, 2500], 'zonal' => [3000, 2900], 'metro' => [4300, 3800], 'roi' => [4900, 4700], 'ne_jk' => [7100, 6400],
        ], 'cod_fixed_paise' => 3000, 'cod_percent' => 2, 'rto' => 'forward']],
    ]);
    config()->set('shipping.expected_rto_percent', ['prepaid' => 0, 'cod' => 0]);
    config()->set('shipping.rate_sources', [EkartRateSource::class]);
});

/** Commission 10%, closing fee ₹20, GST on fees 18%, TCS 0.5%, TDS 0.1% */
function pricingSchedule(): FeeSchedule
{
    $schedule = FeeSchedule::create([
        'name' => 'Standard', 'version' => 1, 'status' => FeeScheduleStatus::Active, 'effective_from' => now()->subDay(),
        'gst_rate' => 18.00, 'tcs_rate' => 0.50, 'tds_standard_rate' => 0.10, 'tds_no_pan_rate' => 5.00, 'default_weight_grams' => 500,
    ]);
    FeeCommissionSlab::create(['fee_schedule_id' => $schedule->id, 'vertical_id' => null, 'min_price' => 0, 'max_price' => null, 'rate_bps' => 1000]);
    FeeClosingSlab::create(['fee_schedule_id' => $schedule->id, 'min_price' => 0, 'max_price' => null, 'fee_amount' => 2000]);
    // Khilauna's flat shipping rate for sellers: ₹90 up to 2 kg, +₹35 per kg, the same in every zone
    foreach (['local', 'regional', 'national'] as $zone) {
        FeeShippingSlab::create(['fee_schedule_id' => $schedule->id, 'min_weight_grams' => 0, 'max_weight_grams' => 2000, 'zone' => $zone, 'fee_amount' => 9000, 'is_default' => true]);
        for ($kg = 3; $kg <= 10; $kg++) {
            FeeShippingSlab::create(['fee_schedule_id' => $schedule->id, 'min_weight_grams' => ($kg - 1) * 1000 + 1, 'max_weight_grams' => $kg === 10 ? null : $kg * 1000, 'zone' => $zone, 'fee_amount' => 9000 + ($kg - 2) * 3500, 'is_default' => false]);
        }
    }

    return $schedule;
}

test('a small box goes on the cheapest plan for each destination, GST included', function () {
    $box = app(BoxShippingEstimatorInterface::class)->estimate(20, 20, 5, 400);

    expect($box->chargeableGrams)->toBe(400)->and($box->sizeDecides())->toBeFalse()
        // Tiered is cheapest everywhere paid online: ₹28…₹71 + 18%
        ->and(array_column($box->zones, 'prepaid'))->toBe([3304, 3540, 5074, 5782, 8378])
        // COD: Tiered adds ₹30, so far away Flat (₹90, no COD charge) wins
        ->and($box->zones['ne_jk']['cod'])->toBe(10620)
        ->and($box->minPaise())->toBe(3304)->and($box->maxPaise())->toBe(10620)
        ->and($box->averagePaise())->toBe(5216);
});

test('a large flat painting is charged by its size, and a thinner box costs less', function () {
    $estimator = app(BoxShippingEstimatorInterface::class);
    $box = $estimator->estimate(55, 70, 7, 1200);

    // 55 × 70 × 7 ÷ 5000 = 5.39 kg: Flat ₹90 + 4 × ₹35 = ₹230 + 18%, anywhere
    expect($box->volumetricGrams)->toBe(5390)->and($box->chargeableGrams)->toBe(5390)->and($box->sizeDecides())->toBeTrue()
        ->and($box->minPaise())->toBe(27140)->and($box->maxPaise())->toBe(27140);

    expect($estimator->estimate(55, 70, 3, 1200)->averagePaise())->toBe(14750);
});

test('another courier plugs in as a rate source; a same-day partner never counts towards the price', function () {
    $cheap = new class implements ShippingRateSourceInterface
    {
        public function service(): string
        {
            return self::STANDARD;
        }

        public function name(): string
        {
            return 'Cheap courier';
        }

        public function cheapestPaise(int $chargeableGrams, string $zone, bool $isCod, int $invoicePaise): ?int
        {
            return $zone === 'roi' ? 1000 : null;
        }
    };
    $sameDay = new class implements ShippingRateSourceInterface
    {
        public function service(): string
        {
            return self::SAME_DAY;
        }

        public function name(): string
        {
            return 'Same day';
        }

        public function cheapestPaise(int $chargeableGrams, string $zone, bool $isCod, int $invoicePaise): ?int
        {
            return $zone === 'local' ? 100 : null;
        }
    };
    app()->instance('test.cheap', $cheap);
    app()->instance('test.same-day', $sameDay);
    config()->set('shipping.rate_sources', [EkartRateSource::class, 'test.cheap', 'test.same-day']);

    $estimator = app(BoxShippingEstimatorInterface::class);
    $standard = $estimator->estimate(20, 20, 5, 400);
    expect($standard->zones['roi']['prepaid'])->toBe(1180)->and($standard->zones['local']['prepaid'])->toBe(3304);

    $quick = $estimator->estimate(20, 20, 5, 400, service: ShippingRateSourceInterface::SAME_DAY);
    expect(array_keys($quick->zones))->toBe(['local'])->and($quick->zones['local']['prepaid'])->toBe(118);
});

test('what the seller wants in the bank becomes the lowest whole-rupee customer price that pays it', function () {
    pricingSchedule();
    $calc = app(SettlementPriceCalculator::class);
    $box = $calc->box(20, 20, 5, 400);

    // Khilauna's flat shipping fee: ₹90 + 18% GST = ₹106.20 for this box, the seller claims the GST back
    expect($calc->shippingFor($box))->toBe(10620)
        ->and($calc->shippingFor($calc->box(55, 70, 7, 1200)))->toBe(27140); // 5.39 kg: ₹90 + 4 × ₹35 = ₹230 + GST

    // One invoice: the seller sells at the whole price and pays commission, closing fee and the ₹90 shipping fee
    $price = $calc->forSettlement(45000, $box, 18.0);
    expect($price->customerPricePaise)->toBe(66200)->and($price->sellerPricePaise)->toBe(66200)->and($price->shippingPaise)->toBe(9000)
        ->and($price->settlementPaise)->toBeGreaterThanOrEqual(45000)->toBeLessThan(45100)
        ->and($price->feesPaise)->toBe(6620 + 2000)
        ->and($price->sellerPricePaise - $price->feesPaise - $price->shippingPaise - $price->taxesPaise)->toBe($price->settlementPaise);

    // One rupee less would not pay ₹450
    expect($calc->forCustomerPrice(66100, $box, 18.0)->settlementPaise)->toBeLessThan(45000);
    // And the other way round gives the same answer
    expect($calc->forCustomerPrice(66200, $box, 18.0)->settlementPaise)->toBe($price->settlementPaise);
});

test('the calculator shows the customer price, the shipping range and a packing tip', function () {
    pricingSchedule();

    Livewire::test('settlement-calculator', ['mode' => 'seller'])
        ->set('amount', '450')->set('length', '20')->set('width', '20')->set('height', '5')->set('weight', '400')
        ->assertSeeHtml('data-test="calc-customer-price"')->assertSee('₹662')->assertSee('₹106.20')
        // Sellers never see what couriers charge Khilauna
        ->assertDontSeeHtml('data-test="calc-courier-costs"')->assertDontSee('₹33.04')
        ->set('from', 'price')->set('amount', '662')->assertSee('₹662')
        ->set('length', '55')->set('width', '70')->set('height', '7')->set('weight', '1200')
        ->assertSeeHtml('data-test="calc-size-decides"')->assertSeeHtml('data-test="calc-tip"');

    // The owner sees the couriers' own costs too
    Livewire::test('settlement-calculator', ['mode' => 'admin'])
        ->set('length', '20')->set('width', '20')->set('height', '5')->set('weight', '400')
        ->assertSeeHtml('data-test="calc-courier-costs"')->assertSee('₹33.04 – ₹106.20');

    // Artisans see only the shipping, in Hindi when they read Hindi
    Livewire::test('settlement-calculator', ['mode' => 'maker', 'lang' => 'hi'])
        ->assertDontSeeHtml('data-test="calc-breakdown"')->assertSee('इस डिब्बे का शिपिंग चार्ज')->assertDontSeeHtml('data-test="calc-courier-costs"');
});

test('sellers see the calculator only once it is switched on; the owner can try it first', function () {
    pricingSchedule();
    $seller = User::factory()->create();
    SellerProfile::factory()->approved()->create(['user_id' => $seller->id]);

    $this->actingAs($seller->fresh())->get(route('seller.fees.calculator'))->assertOk()->assertDontSee('data-test="seller-settlement-calculator"', false);
    config()->set('pricing.enabled', true);
    $this->actingAs($seller->fresh())->get(route('seller.fees.calculator'))->assertOk()->assertSee('data-test="seller-settlement-calculator"', false);

    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('Fees '.uniqid(), 'admin');
    $role->givePermissionTo([AdminPermissions::FEES_VIEW]);
    $admin->assignRole($role);
    $this->actingAs($admin->fresh(), 'admin')->get(route('admin.fees.settlement-preview'))->assertOk()->assertSee('Settlement Pricing Preview');
});

test('a signed-in artisan opens the shipping check from their home page', function () {
    config(['makers.enabled' => true]);
    (new MakersServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();
    $maker = Maker::forceCreate([
        'status' => Maker::ACTIVE, 'name' => 'Sita Devi', 'mobile' => '9876501234', 'craft' => 'Sikki', 'state' => 'Bihar',
        'source' => 'admin', 'tax_model' => 'unregistered_handmade', 'pin_hash' => Hash::make('482915'),
        'pin_must_change' => false, 'pin_set_at' => now()->subDay(),
    ]);
    $session = [EnsureMakerSignedIn::SESSION_PIN => $maker->pin_set_at?->getTimestamp(), 'maker_lang' => 'en'];

    $this->actingAs($maker, 'maker')->withSession($session);
    Auth::shouldUse('web');
    $this->get(route('maker.me'))->assertOk()->assertSee('data-test="maker-ship-check-link"', false);
    $this->get(route('maker.shipping-check'))->assertOk()->assertSee('Check shipping cost')->assertSee('data-test="calc-box"', false);
});

// ---- F2: listings remember what the seller gets ----

/**
 * An approved product made by the seller: one variant with a packed box 20×20×5, 400 g; a ₹662 listing (MRP ₹999).
 *
 * @return array{user: User, seller: SellerProfile, product: Product, variant: ProductVariant, listing: Listing}
 */
function f2Shop(bool $packed = true): array
{
    if (FeeSchedule::count() === 0) {
        pricingSchedule();
    }
    $user = User::factory()->create();
    $seller = SellerProfile::factory()->create(['user_id' => $user->id, 'status' => SellerStatus::Approved, 'pan' => 'ABCDE1234F']);
    $brand = Brand::create(['name' => 'Lamp Co '.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'Decor '.uniqid()]);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'Lamps '.uniqid(), 'hsn_code' => '9405', 'gst_rate' => 18.0]);
    $product = Product::create(['vertical_id' => $vert->id, 'brand_id' => $brand->id, 'title' => 'Night lamp', 'description' => 'A lamp', 'created_by' => $seller->id, 'qc_status' => ProductQcStatus::Approved]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'variant_attributes' => [], 'qc_status' => VariantQcStatus::Approved,
        'weight' => $packed ? 0.4 : null, 'dimensions' => $packed ? ['length' => 20, 'width' => 20, 'height' => 5] : null]);
    SellerProductDeclaration::factory()->create(['seller_profile_id' => $seller->id, 'product_id' => $product->id]);
    $listing = Listing::create(['seller_profile_id' => $seller->id, 'product_variant_id' => $variant->id, 'sku' => 'LAMP-'.uniqid(), 'mrp' => 99900, 'selling_price' => 66200, 'stock' => 5, 'status' => ListingStatus::Active]);

    return ['user' => $user, 'seller' => $seller->fresh(), 'product' => $product, 'variant' => $variant, 'listing' => $listing->fresh()];
}

test('a listing knows what the seller gets at its price, and the price for what they want', function () {
    ['listing' => $listing, 'variant' => $variant] = f2Shop();
    $pricer = app(ListingPricer::class);

    expect(ListingPricer::packedGrams($variant))->toBe(400)->and(ListingPricer::boxCm($variant))->toBe(['length' => 20, 'width' => 20, 'height' => 5])
        ->and($pricer->quote($listing)->settlementPaise)->toBeGreaterThanOrEqual(45000)->toBeLessThan(45100)
        ->and($pricer->priceFor($listing, 45000)->customerPricePaise)->toBe(66200);

    ['listing' => $unpacked] = f2Shop(packed: false);
    expect($pricer->quote($unpacked))->toBeNull();
});

test('the backfill remembers what each seller gets at the current price without changing any price', function () {
    ['listing' => $listing] = f2Shop();
    ['listing' => $unpacked] = f2Shop(packed: false);

    $this->artisan('pricing:backfill-settlements')->expectsOutputToContain('Would save "you get" for 1 listing(s)')->assertSuccessful();
    expect($listing->fresh()->settlement_paise)->toBeNull();

    $this->artisan('pricing:backfill-settlements --apply')->expectsOutputToContain('1 need a packed box size first')->assertSuccessful();
    expect($listing->fresh()->settlement_paise)->toBeGreaterThanOrEqual(45000)->and($listing->fresh()->selling_price)->toBe(66200)
        ->and($unpacked->fresh()->settlement_paise)->toBeNull();
});

test('once live, prices follow what the seller gets when costs change, never above MRP, and every change is logged', function () {
    ['listing' => $listing] = f2Shop();
    $listing->forceFill(['settlement_paise' => 45000])->save();

    // Not live: nothing moves
    $this->artisan('pricing:refresh-prices')->expectsOutputToContain('not live')->assertSuccessful();

    config()->set('pricing.live', true);
    // Khilauna raises its flat shipping fee to ₹100: the price rises to keep what the seller gets
    FeeShippingSlab::where('min_weight_grams', 0)->update(['fee_amount' => 10000]);
    $this->artisan('pricing:refresh-prices')->assertSuccessful();
    expect($listing->fresh()->selling_price)->toBe(67500);
    $log = ListingPriceChange::sole();
    expect($log->old_price_paise)->toBe(66200)->and($log->new_price_paise)->toBe(67500)->and($log->source)->toBe('system')->and($log->shipping_paise)->toBe(10000);

    // A price above the MRP is not applied
    $listing->fresh()->forceFill(['mrp' => 67000, 'selling_price' => 66200])->save();
    expect(app(ListingPricer::class)->refresh($listing->fresh()))->toBe(ListingPricer::ABOVE_MRP)
        ->and($listing->fresh()->selling_price)->toBe(66200);
});

test('without a packed box, offers still save before go-live with a reminder, and are refused once live', function () {
    config()->set('pricing.enabled', true);
    ['user' => $user, 'product' => $product, 'variant' => $variant] = f2Shop(packed: false);

    Livewire::actingAs($user)->test('pages::seller.products-edit', ['product' => $product])
        ->set("sellerListings.{$variant->id}.stock", '9')
        ->call('saveListingOffers')->assertHasNoErrors()->assertSeeHtml('data-test="packing-warning"');
    expect(Listing::where('product_variant_id', $variant->id)->value('stock'))->toBe(9);

    config()->set('pricing.live', true);
    Livewire::actingAs($user)->test('pages::seller.products-edit', ['product' => $product])
        ->set("sellerListings.{$variant->id}.stock", '7')
        ->call('saveListingOffers')->assertHasErrors("sellerListings.{$variant->id}.selling_price");
    expect(Listing::where('product_variant_id', $variant->id)->value('stock'))->toBe(9);
});

test('the creator saves the packed box, and "I want" fills the price', function () {
    config()->set('pricing.enabled', true);
    ['user' => $user, 'product' => $product, 'variant' => $variant] = f2Shop(packed: false);

    $page = Livewire::actingAs($user)->test('pages::seller.products-edit', ['product' => $product])
        ->assertSeeHtml('data-test="packing-card"');

    $page->set("packing.{$variant->id}", ['grams' => '400', 'length' => '20', 'width' => '20', 'height' => '5'])
        ->call('savePacking')->assertHasNoErrors();
    expect($variant->fresh()->weight)->toBe(0.4)->and($variant->fresh()->dimensions)->toBe(['length' => 20, 'width' => 20, 'height' => 5]);

    // "I want ₹450" fills the price, and saving remembers it and logs the change
    $page->set("wanted.{$variant->id}", '450')->call('setFromWanted', $variant->id)
        ->assertSet("sellerListings.{$variant->id}.selling_price", '662')
        ->assertSeeHtml('data-test="you-get-'.$variant->id.'"')
        ->call('saveListingOffers')->assertHasNoErrors();

    $listing = Listing::where('product_variant_id', $variant->id)->sole();
    expect($listing->selling_price)->toBe(66200)->and($listing->settlement_paise)->toBeGreaterThanOrEqual(45000)
        ->and(ListingPriceChange::count())->toBe(0); // same price: nothing to log

    // A new price is logged, and "you get" follows it
    $page->set("sellerListings.{$variant->id}.selling_price", '700')->call('saveListingOffers')->assertHasNoErrors();
    $log = ListingPriceChange::sole();
    expect($log->source)->toBe('seller')->and($log->old_price_paise)->toBe(66200)->and($log->new_price_paise)->toBe(70000)
        ->and($listing->fresh()->settlement_paise)->toBeGreaterThan(45000);
});

test('another seller of the same product cannot change its packing', function () {
    config()->set('pricing.enabled', true);
    ['product' => $product] = f2Shop();
    $other = User::factory()->create();
    SellerProfile::factory()->create(['user_id' => $other->id, 'status' => SellerStatus::Approved]);

    Livewire::actingAs($other)->test('pages::seller.products-edit', ['product' => $product])
        ->assertSee('20 x 20 x 5 cm, 400 g')->call('savePacking')->assertForbidden();
});

// ---- F3: orders split Khilauna's shipping from the seller's sale ----

/** Places one unit of the listing for a new customer in Bihar, cash on delivery, at the listing's price. */
function f3Place(Listing $listing): Order
{
    $customer = User::factory()->create();
    $address = CustomerAddress::create([
        'user_id' => $customer->id, 'name' => 'Ravi K', 'phone' => '9876543210', 'pincode' => '800001', 'locality' => 'Boring Road',
        'address_line' => 'Flat 2', 'city' => 'Patna', 'state' => 'Bihar', 'type' => 'home', 'is_default' => true,
    ]);

    return app(OrderService::class)->place(new PlaceOrderData(
        userId: $customer->id, addressId: $address->id, paymentMethod: 'cash_on_delivery',
        lines: [['listing_id' => $listing->id, 'qty' => 1]], expectedTotal: (int) $listing->selling_price, idempotencyKey: (string) Str::ulid(),
    ));
}

test('one invoice: the seller sells at the whole price and pays Khilauna\'s flat shipping fee with the other fees', function () {
    ['listing' => $listing] = f2Shop();
    app(ListingPricer::class)->remember($listing, (int) $listing->selling_price, null);
    config()->set('pricing.live', true);

    $order = f3Place($listing->fresh());
    $item = OrderItem::sole();
    expect($order->grand_total)->toBe(66200)->and($order->delivery_fee)->toBe(0)
        ->and($item->line_total)->toBe(66200)->and($item->unit_logistics_paise)->toBe(0)
        ->and($item->invoicedTotalPaise())->toBe(66200)
        ->and($item->gst_amount)->toBe((int) round(66200 - 66200 / 1.18));

    // Fees on ₹662: 10% commission, ₹20 closing fee and the ₹90 flat shipping fee
    $snapshot = OrderItemFeeSnapshot::sole();
    expect($snapshot->selling_price)->toBe(66200)->and($snapshot->shipping_fee_amount)->toBe(9000)->and($snapshot->commission_amount)->toBe(6620)
        ->and($snapshot->net_payout)->toBe($listing->fresh()->settlement_paise);

    $settlement = SellerOrderSettlement::where('seller_order_id', $item->seller_order_id)->sole();
    expect($settlement->gross_amount)->toBe(66200)->and($settlement->net_payout)->toBe($snapshot->net_payout);
});

test('once live, delivery is free everywhere and the delivery charge cannot add a second shipping', function () {
    ['listing' => $listing, 'product' => $product, 'variant' => $variant] = f2Shop();
    DeliveryChargeSetting::query()->firstOrNew()->fill(['enabled' => true])->save();
    expect((new DeliveryChargeCalculator)->enabled())->toBeTrue();

    config()->set('pricing.live', true);
    expect((new DeliveryChargeCalculator)->enabled())->toBeFalse();
    $this->get(route('product.show', ['slug' => $product->slug, 'upid' => $variant->upid]))->assertOk()->assertSee('Free delivery');
});

test('a customer refund gives back the whole price, and the seller\'s credit note covers the whole invoice', function () {
    ['listing' => $listing] = f2Shop();
    app(ListingPricer::class)->remember($listing, (int) $listing->selling_price, null);
    config()->set('pricing.live', true);
    f3Place($listing->fresh());
    $item = OrderItem::sole();
    SellerOrder::whereKey($item->seller_order_id)->update(['invoice_number' => 'S1/2627/00001', 'invoice_date' => now()->toDateString()]);

    $refund = app(CustomerRefundServiceInterface::class)->createRefund('return_request', (string) Str::ulid(), (string) $item->seller_order_id, [$item->id => 1], true);

    expect($refund->amountPaise)->toBe(66200)
        ->and(CreditNote::sole()->total_paise)->toBe(66200);
});

test('the seller pays Khilauna\'s flat rate on the charged weight: a light but large box pays for its size', function () {
    ['listing' => $listing, 'variant' => $variant] = f2Shop();
    // A painting: 1.2 kg, but its 55 × 70 × 7 box counts as 5.39 kg
    $variant->update(['weight' => 1.2, 'dimensions' => ['length' => 55, 'width' => 70, 'height' => 7]]);

    f3Place($listing->fresh());

    // ₹90 up to 2 kg + 4 × ₹35 = ₹230, before GST
    expect(OrderItemFeeSnapshot::sole()->shipping_fee_amount)->toBe(23000);
});

test('until it is live, the calculator says it is a preview', function () {
    pricingSchedule();
    Livewire::test('settlement-calculator', ['mode' => 'seller'])->assertSeeHtml('data-test="calc-preview-note"');
    config()->set('pricing.live', true);
    Livewire::test('settlement-calculator', ['mode' => 'seller'])->assertDontSeeHtml('data-test="calc-preview-note"');
});
