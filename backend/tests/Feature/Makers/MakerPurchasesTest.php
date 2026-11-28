<?php

use App\Alerts\Models\OrderAlertSetting;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Makers\Mail\MakerAlertMail;
use App\Makers\MakerProductService;
use App\Makers\MakerPurchaseService;
use App\Makers\MakerService;
use App\Makers\MakersServiceProvider;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerLedgerEntry;
use App\Makers\Models\MakerOrderItem;
use App\Makers\Models\MakerPurchaseOrder;
use App\Makers\Models\MakerSetting;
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
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\Order;
use App\Orders\Services\OrderService;
use App\Services\UpidGenerator;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// docs/prompts/artisan-makers.md, A3: purchase orders and payment

function a3On(): void
{
    config(['makers.enabled' => true]);
    (new MakersServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();
}

function a3Admin(array $permissions): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('A3 '.uniqid(), 'admin');
    $role->givePermissionTo($permissions);
    $admin->assignRole($role);

    return $admin->fresh();
}

/**
 * A maker's ₹999 toy (bought for ₹715.14) linked to the house seller, and an order of 2.
 *
 * @return array{maker: Maker, listing: Listing, admin: Admin, order: Order|null, customer: User, address: CustomerAddress}
 */
function a3Shop(bool $placeOrder = true): array
{
    $brand = Brand::create(['name' => 'Khilauna', 'slug' => 'k-'.uniqid(), 'status' => BrandStatus::Approved]);
    $category = Category::create(['name' => 'Soft toys', 'slug' => 'st-'.uniqid()]);
    $vertical = Vertical::create(['category_id' => $category->id, 'name' => 'Crochet toys', 'slug' => 'ct-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 5.0]);
    $house = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved, 'store_name' => 'Origin Items', 'gstin' => '06AAACO1234A1Z5', 'pickup_state' => 'Haryana']);
    $product = Product::create(['vertical_id' => $vertical->id, 'brand_id' => $brand->id, 'title' => 'Crochet Bunny', 'slug' => 'bunny-'.uniqid(), 'description' => 'Bunny', 'qc_status' => ProductQcStatus::Approved]);
    ProductImage::create(['product_id' => $product->id, 'path' => 'products/b.jpg', 'is_primary' => true, 'status' => ProductImageStatus::Live, 'sort_order' => 1]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'qc_status' => VariantQcStatus::Approved, 'weight' => 0.4]);
    $listing = Listing::create(['seller_profile_id' => $house->id, 'product_variant_id' => $variant->id, 'sku' => 'B-'.Str::upper(Str::random(5)), 'mrp' => 129900, 'selling_price' => 99900, 'stock' => 20, 'status' => ListingStatus::Active]);
    MakerSetting::create(['house_seller_profile_id' => $house->id, 'handicraft_vertical_ids' => [$vertical->id]]);
    OrderAlertSetting::create(['recipients' => ['owner@example.com'], 'kinds' => ['makers']]);

    $admin = a3Admin([AdminPermissions::MAKERS_VIEW, AdminPermissions::MAKERS_MANAGE, AdminPermissions::ORDERS_VIEW]);
    $maker = app(MakerService::class)->addByAdmin(['name' => 'Meena Devi', 'mobile' => '9876543210', 'craft' => 'Crochet', 'state' => 'Uttar Pradesh'], 'visit', 'hi', $admin->id, null, true);
    app(MakerProductService::class)->link($maker, $listing, $admin->id, true);

    $customer = User::factory()->create();
    $address = CustomerAddress::create(['user_id' => $customer->id, 'name' => 'Priya', 'phone' => '9876501234', 'pincode' => '122001', 'locality' => 'S14', 'address_line' => '12 Road', 'city' => 'Gurugram', 'state' => 'Haryana', 'type' => 'home', 'is_default' => true]);

    $order = $placeOrder ? app(OrderService::class)->place(new PlaceOrderData(
        userId: $customer->id, addressId: $address->id, paymentMethod: 'cash_on_delivery',
        lines: [['listing_id' => $listing->id, 'qty' => 2]], expectedTotal: 199800,
        idempotencyKey: (string) Str::ulid(), source: 'cart',
    )) : null;

    return compact('maker', 'listing', 'admin', 'order', 'customer', 'address');
}

function a3Receive(MakerPurchaseOrder $po): void
{
    $purchases = app(MakerPurchaseService::class);
    $purchases->moveTo($po, 'received');
    $purchases->moveTo($po->fresh(), 'qc_passed', 'Stitching fine');
}

beforeEach(fn () => Mail::fake());

test('an order of a maker\'s product raises a purchase order for them, and the owner hears', function () {
    a3On();
    ['maker' => $maker, 'order' => $order] = a3Shop();

    $po = MakerPurchaseOrder::sole();
    expect($po)->maker_id->toBe($maker->id)->status->toBe('raised')->order_id->toBe($order->id)->total_paise->toBe(2 * 71514)
        ->number->toBe('MPO-'.now()->year.'-0001')
        ->and($po->lines()->sole())->qty->toBe(2)->unit_payout_paise->toBe(71514);
    Mail::assertQueued(MakerAlertMail::class, fn ($m) => str_contains($m->headline, $po->number));

    // Running it again adds nothing
    expect(app(MakerPurchaseService::class)->raiseForOrder($order->id))->toBe([]);
});

test('QC passed buys the pieces: purchase voucher, payment held, due by 44 days after receipt at the latest', function () {
    a3On();
    a3Shop();
    $po = MakerPurchaseOrder::sole();
    $purchases = app(MakerPurchaseService::class);

    expect(fn () => $purchases->moveTo($po, 'qc_passed'))->toThrow(DomainException::class, 'can\'t become');
    a3Receive($po);

    $po->refresh();
    expect($po)->status->toBe('qc_passed')->voucher_number->toBe('PV-'.now()->year.'-0001');
    $entry = MakerLedgerEntry::sole();
    expect($entry)->type->toBe('purchase')->status->toBe('on_hold')->amount_paise->toBe(143028)
        ->and($entry->cap_at->diffInDays($po->received_at))->toEqual(-44.0);
    expect($purchases->balances($po->maker))->toBe(['on_hold' => 143028, 'due' => 0, 'paid' => 0]);
});

test('a held payment becomes due when the return window closes after delivery, or at the 44-day limit', function () {
    a3On();
    ['order' => $order] = a3Shop();
    a3Receive(MakerPurchaseOrder::sole());
    $purchases = app(MakerPurchaseService::class);

    expect($purchases->releaseDue())->toBe(0);

    // Delivered 8 days ago: the 7-day return window has closed
    $order->sellerOrders()->withoutGlobalScopes()->update(['status' => SellerOrderStatus::Delivered->value, 'delivered_at' => now()->subDays(8)]);
    Artisan::call('makers:release-payments');
    expect(MakerLedgerEntry::sole()->status)->toBe('due');
    Mail::assertQueued(MakerAlertMail::class, fn ($m) => str_contains($m->headline, 'payment(s) now due'));
});

test('without a delivery the payment is still due at the 44-day limit', function () {
    a3On();
    a3Shop();
    a3Receive(MakerPurchaseOrder::sole());

    $this->travel(43)->days();
    expect(app(MakerPurchaseService::class)->releaseDue())->toBe(0);
    $this->travel(2)->days();
    expect(app(MakerPurchaseService::class)->releaseDue())->toBe(1);
});

test('a customer return goes back to the maker: a debit note is taken off what we owe', function () {
    a3On();
    ['maker' => $maker, 'order' => $order] = a3Shop();
    $po = MakerPurchaseOrder::sole();
    a3Receive($po);
    $purchases = app(MakerPurchaseService::class);
    $line = $po->lines()->sole();

    // The return reaching us (as the Returns module announces it)
    $orderItemId = MakerOrderItem::sole()->order_item_id;
    expect($purchases->returnReceived([$orderItemId => 1]))->toBe(1);

    $return = MakerLedgerEntry::where('type', 'purchase_return')->sole();
    expect($return)->amount_paise->toBe(-71514)->document_number->toBe('DN-'.now()->year.'-0001')
        ->and($line->fresh()->returned_qty)->toBe(1);
    expect(fn () => $purchases->recordReturn($line, 2, null))->toThrow(DomainException::class, 'between 1 and 1');

    $this->travel(45)->days();
    $purchases->releaseDue();
    expect($purchases->balances($maker))->toBe(['on_hold' => 0, 'due' => 71514, 'paid' => 0]);
});

test('admin records a payment with its UTR: only with payment details, never more than is due, each UTR once', function () {
    a3On();
    ['maker' => $maker, 'admin' => $admin] = a3Shop();
    a3Receive(MakerPurchaseOrder::sole());
    $this->travel(45)->days();
    $purchases = app(MakerPurchaseService::class);
    $purchases->releaseDue();

    expect(fn () => $purchases->recordPayment($maker, 10000, 'UTR123456', now(), $admin->id))->toThrow(DomainException::class, 'PAN and bank');
    app(MakerService::class)->update($maker, ['name' => 'Meena Devi', 'mobile' => '9876543210', 'craft' => 'Crochet', 'state' => 'Uttar Pradesh'],
        ['pan' => 'ABCDE1234F', 'bank_account_holder' => 'Meena Devi', 'bank_account_number' => '123456789012', 'bank_ifsc' => 'SBIN0001234', 'tax_model' => 'unregistered_handmade']);
    $maker->refresh();

    expect(fn () => $purchases->recordPayment($maker, 200000, 'UTR123456', now(), $admin->id))->toThrow(DomainException::class, 'due now');
    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.show', ['maker' => $maker])
        ->set('paymentAmount', '1430.28')->set('paymentUtr', 'utr998877')->call('recordPayment')->assertHasNoErrors();

    expect($purchases->balances($maker))->toBe(['on_hold' => 0, 'due' => 0, 'paid' => 143028])
        ->and(MakerLedgerEntry::where('type', 'payment')->sole()->utr)->toBe('UTR998877');
    expect(fn () => $purchases->recordPayment($maker, 100, 'UTR998877', now(), $admin->id))->toThrow(DomainException::class);
});

test('a customer\'s cancelled package cancels the maker\'s purchase order not yet sent', function () {
    a3On();
    ['order' => $order, 'customer' => $customer] = a3Shop();

    app(OrderService::class)->cancelSellerOrder($order->sellerOrders()->first(), 'customer', $customer->id, 'Changed my mind');

    expect(MakerPurchaseOrder::sole())->status->toBe('cancelled')->cancelled_at->not->toBeNull();
});

test('QC failed needs a note, buys nothing and tells the owner; stock orders are due at once', function () {
    a3On();
    ['maker' => $maker, 'admin' => $admin] = a3Shop();
    $po = MakerPurchaseOrder::sole();
    $purchases = app(MakerPurchaseService::class);
    $purchases->moveTo($po, 'received');

    expect(fn () => $purchases->moveTo($po->fresh(), 'qc_failed'))->toThrow(DomainException::class, 'what failed');
    $purchases->moveTo($po->fresh(), 'qc_failed', 'Loose eyes');
    expect(MakerLedgerEntry::count())->toBe(0);
    Mail::assertQueued(MakerAlertMail::class, fn ($m) => str_starts_with($m->headline, 'QC failed'));

    $stock = $purchases->raiseForStock($maker->makerListings()->with('maker', 'listing.variant.product.vertical')->first(), 3, $admin->id);
    expect($stock->order_id)->toBeNull()->and($stock->total_paise)->toBe(3 * 71514);
    a3Receive($stock);
    expect(MakerLedgerEntry::sole())->status->toBe('due');
});

test('the purchase voucher and debit note print for admins who manage makers', function () {
    a3On();
    ['admin' => $admin] = a3Shop();
    $po = MakerPurchaseOrder::sole();
    a3Receive($po);
    $return = app(MakerPurchaseService::class)->recordReturn($po->lines()->sole(), 1, $admin->id);

    $this->actingAs($admin, 'admin')->get(route('admin.makers.voucher', $po))->assertOk()
        ->assertSee('Purchase Voucher')->assertSee('PV-'.now()->year.'-0001')->assertSee('₹1,430.28')->assertSee('Not registered');
    $this->actingAs($admin, 'admin')->get(route('admin.makers.debit-note', $return))->assertOk()
        ->assertSee('Debit Note')->assertSee('₹715.14');
    $this->actingAs($admin, 'admin')->get(route('admin.makers.purchase-orders.show', $po))->assertOk()->assertSee('QC passed (bought)');

    $viewer = a3Admin([AdminPermissions::MAKERS_VIEW]);
    $this->actingAs($viewer, 'admin')->get(route('admin.makers.voucher', $po))->assertForbidden();
});

test('switched off, an order of a maker\'s product raises nothing', function () {
    config(['makers.enabled' => false]);
    a3Shop();

    expect(MakerOrderItem::count())->toBe(0)->and(MakerPurchaseOrder::count())->toBe(0);
});
