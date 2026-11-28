<?php

use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Makers\MakerProductService;
use App\Makers\MakerService;
use App\Makers\MakersServiceProvider;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerOrderItem;
use App\Makers\Models\MakerSetting;
use App\Makers\PayoutCalculator;
use App\Models\Admin;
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
use App\Orders\Services\OrderService;
use App\Services\UpidGenerator;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// docs/prompts/artisan-makers.md, A2: products and prices

function a2On(): void
{
    config(['makers.enabled' => true]);
    (new MakersServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();
}

function a2Admin(array $permissions): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('A2 '.uniqid(), 'admin');
    $role->givePermissionTo($permissions);
    $admin->assignRole($role);

    return $admin->fresh();
}

/**
 * The house seller (Haryana, GST), a soft toy of 400 g at ₹999 (5% GST), an active handmade maker, and a customer.
 *
 * @return array{house: SellerProfile, listing: Listing, vertical: Vertical, maker: Maker, customer: User, address: CustomerAddress, admin: Admin}
 */
function a2Shop(): array
{
    $brand = Brand::create(['name' => 'Khilauna', 'slug' => 'khilauna-'.uniqid(), 'status' => BrandStatus::Approved]);
    $category = Category::create(['name' => 'Soft toys', 'slug' => 'soft-toys-'.uniqid()]);
    $vertical = Vertical::create(['category_id' => $category->id, 'name' => 'Crochet toys', 'slug' => 'crochet-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 5.0]);
    $house = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved, 'store_name' => 'Origin Items', 'gstin' => '06AAACO1234A1Z5', 'pickup_state' => 'Haryana']);
    $product = Product::create(['vertical_id' => $vertical->id, 'brand_id' => $brand->id, 'title' => 'Crochet Bunny', 'slug' => 'crochet-bunny-'.uniqid(), 'description' => 'Soft bunny', 'qc_status' => ProductQcStatus::Approved]);
    ProductImage::create(['product_id' => $product->id, 'path' => 'products/bunny.jpg', 'is_primary' => true, 'status' => ProductImageStatus::Live, 'sort_order' => 1]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'qc_status' => VariantQcStatus::Approved, 'weight' => 0.4]);
    $listing = Listing::create(['seller_profile_id' => $house->id, 'product_variant_id' => $variant->id, 'sku' => 'BUNNY-'.Str::upper(Str::random(5)), 'mrp' => 129900, 'selling_price' => 99900, 'stock' => 10, 'status' => ListingStatus::Active]);

    MakerSetting::create(['house_seller_profile_id' => $house->id, 'handicraft_vertical_ids' => [$vertical->id]]);
    $admin = a2Admin([AdminPermissions::MAKERS_VIEW, AdminPermissions::MAKERS_MANAGE]);
    $maker = app(MakerService::class)->addByAdmin(['name' => 'Meena Devi', 'group_name' => 'Jai Maa SHG', 'mobile' => '9876543210', 'craft' => 'Crochet toys', 'district' => 'Jhansi', 'state' => 'Uttar Pradesh'], 'visit', 'hi', $admin->id, null, true);

    $customer = User::factory()->create();
    $address = CustomerAddress::create(['user_id' => $customer->id, 'name' => 'Priya', 'phone' => '9876501234', 'pincode' => '122001', 'locality' => 'Sector 14', 'address_line' => '12 Main Road', 'city' => 'Gurugram', 'state' => 'Haryana', 'type' => 'home', 'is_default' => true]);

    return compact('house', 'listing', 'vertical', 'maker', 'customer', 'address', 'admin');
}

beforeEach(fn () => Mail::fake());

test('the payout works out as the owner agreed: ₹999 toy of 400 g at 5% GST is bought for ₹715.14', function () {
    $b = (new PayoutCalculator(new MakerSetting))->breakdown(99900, 5.0, 0.4);

    expect($b)->toMatchArray(['gst' => 4757, 'after_gst' => 95143, 'fee' => 14271, 'gateway' => 1998, 'gateway_gst' => 360, 'shipping' => 7000, 'payout' => 71514]);

    $calc = new PayoutCalculator($s = new MakerSetting);
    expect($calc->shipping(900, $s))->toBe(11000)
        ->and($calc->shipping(1200, $s))->toBe(15000) // ₹110 + one extra 500 g step of ₹40
        ->and($calc->breakdown(99900, 5.0, null)['weight_assumed'])->toBeTrue();
});

test('admin saves the rates, and the example follows them', function () {
    a2On();
    $house = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved, 'store_name' => 'Origin Items']);

    Livewire::actingAs(a2Admin([AdminPermissions::MAKERS_VIEW, AdminPermissions::MAKERS_MANAGE]), 'admin')
        ->test('pages::admin.makers.rates')
        ->assertSeeHtml('data-test="example-payout">₹715.14')
        ->set('feePercent', '10')
        ->assertSeeHtml('data-test="example-payout">₹762.71')
        // A big light box: shipping is charged on its size (50 × 40 × 10 ÷ 5000 = 4 kg), not on 400 g
        ->set('exampleLength', '50')->set('exampleWidth', '40')->set('exampleHeight', '10')
        ->assertSee('Shipping charged on 4 kg')->assertDontSeeHtml('data-test="example-payout">₹762.71')
        ->call('save')->assertHasErrors('houseSeller')
        ->set('houseSeller', (string) $house->id)->call('save')->assertHasNoErrors();

    expect(MakerSetting::sole())->house_seller_profile_id->toBe($house->id)->fee_percent->toBe('10.00');

    Livewire::actingAs(a2Admin([AdminPermissions::MAKERS_VIEW]), 'admin')->test('pages::admin.makers.rates')->call('save')->assertForbidden();
});

test('a handmade maker supplies only handicraft types, with the made-by-hand declaration, from the house seller', function () {
    a2On();
    ['listing' => $listing, 'maker' => $maker, 'admin' => $admin, 'vertical' => $vertical] = a2Shop();
    $products = app(MakerProductService::class);

    expect(fn () => $products->link($maker, $listing, $admin->id, false))->toThrow(DomainException::class, 'made by hand');

    MakerSetting::sole()->update(['handicraft_vertical_ids' => []]);
    expect(fn () => $products->link($maker, $listing, $admin->id, true))->toThrow(DomainException::class, 'handicraft list');
    MakerSetting::sole()->update(['handicraft_vertical_ids' => [$vertical->id]]);

    $other = Listing::create(['seller_profile_id' => SellerProfile::factory()->create(['user_id' => User::factory()->create()->id])->id, 'product_variant_id' => $listing->product_variant_id, 'sku' => 'OTHER-1', 'mrp' => 129900, 'selling_price' => 99900, 'stock' => 1, 'status' => ListingStatus::Active]);
    expect(fn () => $products->link($maker, $other, $admin->id, true))->toThrow(DomainException::class, 'seller this maker sells through');

    $link = $products->link($maker, $listing, $admin->id, true);
    expect($link->made_by_hand_declared_at)->not->toBeNull()->and($link->approved_at)->toBeNull();
    expect(fn () => $products->link($maker, $listing, $admin->id, true))->toThrow(DomainException::class, 'already supplied');
});

test('the maker\'s price is saved on the listing, never above the MRP or below the lowest payout', function () {
    a2On();
    ['listing' => $listing, 'maker' => $maker, 'admin' => $admin] = a2Shop();
    $link = app(MakerProductService::class)->link($maker, $listing, $admin->id, true);

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.show', ['maker' => $maker])
        ->assertSee('Khilauna buys it for')->assertSee('₹715.14');
    $page->set("prices.{$link->id}", '1500')->call('savePrice', $link->id)->assertHasErrors("prices.{$link->id}");
    $page->set("prices.{$link->id}", '150')->call('savePrice', $link->id)->assertHasErrors("prices.{$link->id}");
    $page->set("prices.{$link->id}", '1199')->call('savePrice', $link->id)->assertHasNoErrors();

    expect($listing->fresh()->selling_price)->toBe(119900);
});

test('an order of a maker\'s product records the maker and what Khilauna owes, at the price paid', function () {
    a2On();
    ['listing' => $listing, 'maker' => $maker, 'admin' => $admin, 'customer' => $customer, 'address' => $address] = a2Shop();
    app(MakerProductService::class)->link($maker, $listing, $admin->id, true);

    $order = app(OrderService::class)->place(new PlaceOrderData(
        userId: $customer->id,
        addressId: $address->id,
        paymentMethod: 'cash_on_delivery',
        lines: [['listing_id' => $listing->id, 'qty' => 2]],
        expectedTotal: 199800,
        idempotencyKey: (string) Str::ulid(),
        source: 'cart',
    ));

    $line = MakerOrderItem::sole();
    expect($line)->maker_id->toBe($maker->id)->qty->toBe(2)->unit_price_paise->toBe(99900)->unit_payout_paise->toBe(71514)
        ->tax_model->toBe('unregistered_handmade');

    // A later price or rate change never touches it, and recording again adds nothing
    MakerSetting::sole()->update(['fee_percent' => 30]);
    expect(app(MakerProductService::class)->recordOrder($order->id))->toBe(0)
        ->and(MakerOrderItem::sole()->unit_payout_paise)->toBe(71514);
});

test('customers see "Handmade by" and the maker\'s page only once approved, and nothing while the module is off', function () {
    a2On();
    ['listing' => $listing, 'maker' => $maker, 'admin' => $admin] = a2Shop();
    $products = app(MakerProductService::class);
    $link = $products->link($maker, $listing, $admin->id, true);
    $product = $listing->variant->product;
    $productUrl = route('product.show', ['slug' => $product->slug, 'upid' => $listing->variant->upid]);

    $this->get($productUrl)->assertOk()->assertDontSeeHtml('data-test="handmade-by"');

    $products->approve($link->fresh('maker'), $admin->id);
    $slug = $maker->fresh()->slug;
    expect($slug)->toBe('jai-maa-shg');
    $this->get($productUrl)->assertOk()->assertSeeHtml('data-test="handmade-by"')->assertSee('Jai Maa SHG');
    $this->get("/makers/{$slug}")->assertOk()->assertSee('Handmade by')->assertSee('Crochet Bunny');

    // Switched off: no badge (and the page's route is not there)
    config(['makers.enabled' => false]);
    $this->get($productUrl)->assertOk()->assertDontSeeHtml('data-test="handmade-by"');
    config(['makers.enabled' => true]);

    // A withdrawn maker's badge and page go away
    app(MakerService::class)->withdraw($maker->fresh(), 'phone_call', $admin->id);
    $this->get($productUrl)->assertOk()->assertDontSeeHtml('data-test="handmade-by"');
    $this->get("/makers/{$slug}")->assertNotFound();
});
