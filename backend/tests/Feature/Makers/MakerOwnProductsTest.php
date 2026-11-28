<?php

use App\Catalog\Models\SellerProductDeclaration;
use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerProductService;
use App\Makers\MakerPurchaseService;
use App\Makers\MakerService;
use App\Makers\MakersServiceProvider;
use App\Makers\MakerSubmissionService;
use App\Makers\MakerText;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerLedgerEntry;
use App\Makers\Models\MakerListing;
use App\Makers\Models\MakerPayoutChange;
use App\Makers\Models\MakerPurchaseOrder;
use App\Makers\Models\MakerSetting;
use App\Makers\Models\MakerSubmission;
use App\Makers\PayoutCalculator;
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
use App\Orders\Contracts\PackageLabelLookupInterface;
use App\Orders\DTOs\PlaceOrderData;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\Order;
use App\Orders\Models\SellerOrder;
use App\Orders\Services\OrderService;
use App\Orders\Services\SellerOrderFulfillmentService;
use App\Support\AdminPermissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// docs/prompts/artisan-makers.md, A4b: makers add their own products and set what they want to get

function a4bOn(): void
{
    config(['makers.enabled' => true]);
    (new MakersServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();
}

function a4bAdmin(): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('A4b '.uniqid(), 'admin');
    $role->givePermissionTo([AdminPermissions::MAKERS_VIEW, AdminPermissions::MAKERS_MANAGE]);
    $admin->assignRole($role);

    return $admin->fresh();
}

/**
 * The house seller, a handicraft type (wall art, 12% GST) and another type, a brand, and an active handmade maker
 * with their own PIN.
 *
 * @return array{house: SellerProfile, craft: Vertical, other: Vertical, brand: Brand, maker: Maker}
 */
function a4bShop(): array
{
    $category = Category::create(['name' => 'Home decor', 'slug' => 'decor-'.uniqid()]);
    $craft = Vertical::create(['category_id' => $category->id, 'name' => 'Grass craft wall art', 'slug' => 'grass-'.uniqid(), 'hsn_code' => '4602', 'gst_rate' => 12.0, 'is_active' => true]);
    $other = Vertical::create(['category_id' => $category->id, 'name' => 'LED lamps', 'slug' => 'led-'.uniqid(), 'hsn_code' => '9405', 'gst_rate' => 18.0, 'is_active' => true]);
    $brand = Brand::create(['name' => 'Khilauna Handmade', 'slug' => 'kh-handmade-'.uniqid(), 'status' => BrandStatus::Approved]);
    $house = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved, 'store_name' => 'Origin Items', 'gstin' => '06AAACO1234A1Z5', 'pickup_state' => 'Haryana']);
    MakerSetting::create(['house_seller_profile_id' => $house->id, 'handicraft_vertical_ids' => [$craft->id]]);
    $maker = Maker::forceCreate([
        'status' => Maker::ACTIVE, 'name' => 'Sita Devi', 'group_name' => 'Mithila Sikki Kala', 'mobile' => '9876501234',
        'craft' => 'Sikki grass art', 'district' => 'Darbhanga', 'state' => 'Bihar', 'source' => 'admin',
        'tax_model' => 'unregistered_handmade', 'is_artisan' => true,
        'pin_hash' => Hash::make('482915'), 'pin_must_change' => false, 'pin_set_at' => now()->subDay(),
    ]);

    return ['house' => $house, 'craft' => $craft, 'other' => $other, 'brand' => $brand, 'maker' => $maker->fresh()];
}

function a4bSignIn(Maker $maker): void
{
    Auth::guard('maker')->setUser($maker);
    session()->put(EnsureMakerSignedIn::SESSION_PIN, $maker->pin_set_at?->getTimestamp());
}

/** A complete product the maker filled in and sent */
function a4bSent(Maker $maker, Vertical $craft, int $askRupees = 500): MakerSubmission
{
    $svc = app(MakerSubmissionService::class);
    $s = $svc->saveDraft($maker, null, [
        'title' => 'Sikki grass Om wall frame', 'description' => 'Golden sikki grass on black cloth, framed, made by hand in Darbhanga.',
        'vertical_id' => $craft->id, 'size' => '4 x 4 inch', 'material' => 'Sikki grass, cloth, wood', 'weight_grams' => 400,
        'pieces_per_month' => 20, 'days_to_make' => 3, 'asked_payout_paise' => $askRupees * 100, 'made_by_hand' => true,
    ], [UploadedFile::fake()->image('a.jpg', 800, 800), UploadedFile::fake()->image('b.jpg', 800, 800), UploadedFile::fake()->image('c.jpg', 800, 800)]);
    expect($svc->submit($maker, $s))->toBe([]);

    return $s->fresh();
}

/** A5a: the seller's draft goes live the normal way: admin approves it in product QC (catalog.qc). */
function a4bLive(MakerListing $link): MakerListing
{
    Artisan::call('permissions:sync');
    $qc = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('QC '.uniqid(), 'admin');
    $role->givePermissionTo(['catalog.qc']);
    $qc->assignRole($role);
    $product = $link->listing->variant->product;
    $product->update(['qc_status' => ProductQcStatus::QcPending]); // the seller submitted it
    Livewire::actingAs($qc->fresh(), 'admin')->test('pages::admin.catalog.products')->call('approveProduct', $product->id);

    return $link->fresh();
}

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    Mail::fake();
});

test('the gateway charges GST on its fee, and the sums run backwards to a price ending in 9', function () {
    $settings = new MakerSetting;
    $calc = new PayoutCalculator($settings);

    expect($calc->breakdown(99900, 5.0, 0.4))->toMatchArray(['gateway' => 1998, 'gateway_gst' => 360, 'payout' => 71514]);

    // ₹715.14 needs ₹999; ₹989 would give less
    expect($calc->priceForPayout(71514, 5.0, 0.4))->toBe(99900)
        ->and($calc->breakdown(98900, 5.0, 0.4)['payout'])->toBeLessThan(71514);

    foreach ([5000, 25000, 80000, 250000] as $asked) {
        $price = $calc->priceForPayout($asked, 12.0, 0.7);
        expect($price % 1000)->toBe(900)
            ->and($calc->breakdown($price, 12.0, 0.7)['payout'])->toBeGreaterThanOrEqual($asked)
            ->and($calc->breakdown($price - 1000, 12.0, 0.7)['payout'])->toBeLessThan($asked);
    }
});

test('a maker adds a product on their page, sees the customer price as they type, and sends it when complete', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'other' => $other] = a4bShop();
    a4bSignIn($maker);

    $page = Livewire::test('pages::maker.product-form')
        ->assertSee('Grass craft wall art')->assertDontSee('LED lamps') // a handmade maker without GST: handicraft types only
        ->set('title', 'Sikki grass Om wall frame')
        ->set('verticalId', (string) $craft->id)->set('weightGrams', '400')->set('payout', '500')
        ->assertSeeHtml('data-test="maker-calc-price"');

    $preview = $page->instance()->preview();
    expect($preview['payout'])->toBeGreaterThanOrEqual(50000)->and($preview['price'] % 1000)->toBe(900);

    // Not complete yet: what is missing is listed, nothing is sent
    $page->set('newPhotos', [UploadedFile::fake()->image('one.jpg', 800, 800)])->call('send')->assertSet('missing', fn ($m) => in_array('need_photos', $m, true) && in_array('need_description', $m, true));
    $submission = MakerSubmission::sole();
    expect($submission->status)->toBe('draft')->and($submission->photoList())->toHaveCount(1)
        ->and(Storage::disk('local')->exists($submission->photoList()[0]))->toBeTrue();

    $page->set('newPhotos', [UploadedFile::fake()->image('two.jpg', 800, 800), UploadedFile::fake()->image('three.jpg', 800, 800)])
        ->set('description', 'Golden sikki grass on black cloth, framed, made by hand.')
        ->set('piecesPerMonth', '20')->set('daysToMake', '3')->set('madeByHand', true)
        ->call('send')->assertHasNoErrors()->assertRedirect(route('maker.products'));

    $submission->refresh();
    expect($submission->status)->toBe('submitted')->and($submission->asked_payout_paise)->toBe(50000)
        ->and($submission->made_by_hand_declared_at)->not->toBeNull()->and($submission->photoList())->toHaveCount(3);

    // Still changeable once sent, but never left incomplete
    expect(fn () => app(MakerSubmissionService::class)->saveDraft($maker, $submission, ['title' => 'Changed']))->toThrow(DomainException::class, 'need_description');
    expect($submission->fresh()->title)->toBe('Sikki grass Om wall frame');
    expect(fn () => app(MakerSubmissionService::class)->saveDraft($maker, null, ['vertical_id' => $other->id]))->not->toThrow(Exception::class);
    expect(MakerSubmission::latest('id')->first()->vertical_id)->toBeNull(); // a type they may not supply is not kept
});

test('another maker cannot open someone else\'s product or photos', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft] = a4bShop();
    $submission = a4bSent($maker, $craft);
    $other = Maker::forceCreate(['status' => Maker::ACTIVE, 'name' => 'Other', 'mobile' => '9876509999', 'craft' => 'x', 'state' => 'Bihar', 'source' => 'admin', 'tax_model' => 'unregistered_handmade', 'pin_hash' => Hash::make('482915'), 'pin_must_change' => false, 'pin_set_at' => now()->subDay()]);

    a4bSignIn($other);
    Livewire::test('pages::maker.product-form', ['submission' => $submission->id])->assertNotFound();
    $this->actingAs($other, 'maker')->withSession([EnsureMakerSignedIn::SESSION_PIN => $other->pin_set_at?->getTimestamp()]);
    Auth::shouldUse('web');
    $this->get(route('maker.photo', [$submission->id, 0]))->assertNotFound();
});

test('admin sets the market price; the maker accepts it; approving sends a draft to the seller, live after product QC', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand, 'house' => $house] = a4bShop();
    $submission = a4bSent($maker, $craft, 600);
    $admin = a4bAdmin();

    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.product-review', ['submission' => $submission])
        ->set('marketPrice', '999')->assertSeeHtml('data-test="market-payout"')
        ->call('setMarketPrice')->assertHasNoErrors();
    $submission->refresh();
    expect($submission->status)->toBe('priced')->and($submission->market_price_paise)->toBe(99900);

    // The maker sees what they would get, and accepts
    a4bSignIn($maker);
    $marketPayout = app(MakerSubmissionService::class)->breakdownAt($submission, 99900)['payout'];
    session()->put('maker_lang', 'en');
    Livewire::test('pages::maker.product-form', ['submission' => $submission->id])
        ->assertSee('Market price ₹999 → you would get ₹'.number_format($marketPayout / 100, 2))
        ->call('answer', 'market');
    expect($submission->fresh())->status->toBe('answered')->maker_choice->toBe('market');

    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.product-review', ['submission' => $submission->fresh()])
        ->assertSeeHtml('data-test="approve-submission"')->assertSee('Send to Origin Items')
        ->set('brandId', (string) $brand->id)->set('sellAt', 'market')
        ->call('approve')->assertHasNoErrors();

    // A draft in the seller's account: nothing for customers yet
    $submission->refresh();
    $link = MakerListing::sole();
    $listing = $link->listing;
    $product = $listing->variant->product;
    expect($submission->status)->toBe('sent_to_seller')->and($submission->maker_listing_id)->toBe($link->id)
        ->and($product->qc_status)->toBe(ProductQcStatus::Draft)->and($product->created_by)->toBe($house->id)
        ->and($product->title)->toBe('Sikki grass Om wall frame')
        ->and($listing->seller_profile_id)->toBe($house->id)->and($listing->selling_price)->toBe(99900)->and($listing->stock)->toBe(20)
        ->and($listing->status)->toBe(ListingStatus::Draft)
        ->and($link->approved_at)->toBeNull()->and($link->agreed_payout_paise)->toBe($marketPayout)
        ->and($product->images)->toHaveCount(3)
        ->and(Storage::disk('public')->exists($product->images->first()->path))->toBeTrue()
        ->and(SellerProductDeclaration::where('product_id', $product->id)->value('manufacturer_name'))->toBe('Mithila Sikki Kala');

    // The seller's team opens it in their Add Product wizard, filled in, with the maker's note
    Livewire::actingAs(User::find($house->user_id))->withQueryParams(['draft' => $product->id])->test('pages::seller.products-create')
        ->assertSet('draftProductId', $product->id)->assertSet('title', 'Sikki grass Om wall frame')
        ->assertSeeHtml('data-test="maker-draft-note"')->assertSee('Handmade by Mithila Sikki Kala')
        ->assertSee('they get ₹'.number_format($marketPayout / 100, 2));
    a4bSignIn($maker);
    session()->put('maker_lang', 'en');
    Livewire::test('pages::maker.products')->assertSee('Approved: being prepared for sale');

    // Live only once admin approves it in the normal product QC
    $link = a4bLive($link);
    expect($link->approved_at)->not->toBeNull()->and($link->listing->status)->toBe(ListingStatus::Active)
        ->and($link->listing->variant->product->qc_status)->toBe(ProductQcStatus::Approved)
        ->and($submission->fresh()->status)->toBe('approved');
});

test('each maker can sell through their own seller; documents and new products follow it', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand, 'house' => $house] = a4bShop();
    $other = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved, 'store_name' => 'Mithila Crafts LLP', 'gstin' => '10AAACM1234A1Z5', 'pickup_state' => 'Bihar']);
    $noGst = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved, 'store_name' => 'No GST Shop', 'gstin' => null]);
    $admin = a4bAdmin();

    expect($maker->sellerProfileId())->toBe($house->id); // the default seller until one is chosen

    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.show', ['maker' => $maker])
        ->assertSee('Sells through')
        ->set('sellerId', (string) $noGst->id)->call('saveSeller')->assertHasErrors('sellerId')
        ->set('sellerId', (string) $other->id)->call('saveSeller')->assertHasNoErrors();
    expect($maker->fresh()->sellerProfileId())->toBe($other->id);

    $link = a4bLive(app(MakerSubmissionService::class)->approve(a4bSent($maker->fresh(), $craft), $admin, 'own', $brand->id));
    expect($link->listing->seller_profile_id)->toBe($other->id)->and($link->listing->variant->product->created_by)->toBe($other->id);

    $po = app(MakerPurchaseService::class)->raiseForStock(a4bLive($link), 1, $admin->id);
    app(MakerPurchaseService::class)->moveTo($po, 'received');
    app(MakerPurchaseService::class)->moveTo($po->fresh(), 'qc_passed');
    $this->actingAs($admin, 'admin')->get(route('admin.makers.voucher', $po))->assertOk()->assertSee('Mithila Crafts LLP')->assertSee('10AAACM1234A1Z5');
});

test('a maker who keeps their own payout is sold at the price it needs', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand] = a4bShop();
    $submission = a4bSent($maker, $craft, 600);
    $svc = app(MakerSubmissionService::class);
    $admin = a4bAdmin();

    $svc->setMarketPrice($submission, $admin->id, 79900);
    $svc->answer($maker, $submission->fresh(), 'own');
    expect(fn () => $svc->approve($submission->fresh(), $admin, 'market', $brand->id))->toThrow(DomainException::class, 'not accepted the market price');

    $link = $svc->approve($submission->fresh(), $admin, 'own', $brand->id);
    expect($link->listing->selling_price)->toBe($svc->priceForAsked($submission->fresh()))
        ->and($link->agreed_payout_paise)->toBeGreaterThanOrEqual(60000);
});

test('admin can ask for changes (the maker can edit again) or not accept it', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft] = a4bShop();
    $svc = app(MakerSubmissionService::class);
    $admin = a4bAdmin();

    $first = a4bSent($maker, $craft);
    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.product-review', ['submission' => $first])
        ->set('note', 'Please send a photo in daylight.')->call('requestChanges')->assertHasNoErrors();
    expect($first->fresh())->status->toBe('changes_requested')->review_note->toBe('Please send a photo in daylight.');
    expect($svc->saveDraft($maker, $first->fresh(), ['title' => 'Sikki Om frame, 4 inch', 'description' => $first->description, 'vertical_id' => $craft->id, 'weight_grams' => 400, 'pieces_per_month' => 20, 'days_to_make' => 3, 'asked_payout_paise' => 50000, 'made_by_hand' => true])->title)->toBe('Sikki Om frame, 4 inch');
    expect($svc->submit($maker, $first->fresh()))->toBe([]);

    $svc->reject($first->fresh(), $admin->id, 'We have too many of these.');
    expect($first->fresh()->status)->toBe('rejected');
    expect(fn () => $svc->saveDraft($maker, $first->fresh(), []))->toThrow(DomainException::class, 'not_editable');
});

test('after approval a lower payout applies at once; a higher one waits for the owner, who can raise the MRP', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand] = a4bShop();
    $svc = app(MakerSubmissionService::class);
    $admin = a4bAdmin();
    $link = a4bLive($svc->approve(a4bSent($maker, $craft, 600), $admin, 'own', $brand->id));
    $before = $link->listing->selling_price;
    a4bSignIn($maker);
    session()->put('maker_lang', 'en');

    // 10% lower: applied, the customer price drops
    Livewire::test('pages::maker.on-sale', ['link' => $link->id])->set('newPayout', '540')->call('changePayout')->assertHasNoErrors()->assertSee('Changed. The new price is on sale now.');
    $link->refresh();
    expect($link->agreed_payout_paise)->toBe(54000)->and($link->listing->selling_price)->toBeLessThan($before)
        ->and(MakerPayoutChange::sole()->status)->toBe('applied');

    // Higher: waits; nothing changes on sale
    $priceNow = $link->listing->selling_price;
    $change = $svc->changePayout($maker, $link->fresh(), 70000);
    expect($change->status)->toBe('waiting')->and($link->fresh()->listing->selling_price)->toBe($priceNow);
    Livewire::test('pages::maker.on-sale', ['link' => $link->id])->assertSee('Waiting for Khilauna\'s OK: ₹700');

    // At most two price changes a day: the third waits until tomorrow (India's day)
    expect(fn () => $svc->changePayout($maker, $link->fresh(), 30000))->toThrow(DomainException::class, 'payout_limit_today');
    Livewire::test('pages::maker.on-sale', ['link' => $link->id])->assertSeeHtml('data-test="maker-limit-today"')->assertDontSeeHtml('data-test="maker-changes-left"');
    $this->travel(1)->days();
    Livewire::test('pages::maker.on-sale', ['link' => $link->id])->assertSee('You can change the price 2 more time(s) today.');

    // More than 30% lower also waits (and replaces the one waiting)
    $big = $svc->changePayout($maker, $link->fresh(), 30000);
    expect($big->status)->toBe('waiting')->and($change->fresh()->status)->toBe('declined');

    $svc->decide($big, $admin->id, false);
    expect($big->fresh()->status)->toBe('declined')->and($link->fresh()->agreed_payout_paise)->toBe(54000);

    $up = $svc->changePayout($maker, $link->fresh(), 70000);
    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.products')->assertSee('Payout changes waiting for you')->call('decide', $up->id, true);
    $link->refresh();
    expect($up->fresh()->status)->toBe('approved')->and($link->agreed_payout_paise)->toBe(70000)
        ->and($link->listing->selling_price)->toBe($up->fresh()->new_price_paise)
        ->and($link->listing->mrp)->toBeGreaterThanOrEqual($link->listing->selling_price);
});

test('the maker sets pieces ready to sell and stops or starts selling, only for their own approved products', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand] = a4bShop();
    $svc = app(MakerSubmissionService::class);
    $link = a4bLive($svc->approve(a4bSent($maker, $craft), a4bAdmin(), 'own', $brand->id));
    a4bSignIn($maker);

    Livewire::test('pages::maker.on-sale', ['link' => $link->id])->set('pieces', '7')->call('savePieces')->call('togglePause');
    $listing = $link->fresh()->listing;
    expect($listing->stock)->toBe(7)->and($listing->status)->toBe(ListingStatus::Inactive)->and($listing->paused_at)->not->toBeNull();

    Livewire::test('pages::maker.on-sale', ['link' => $link->id])->call('togglePause');
    expect($link->fresh()->listing->status)->toBe(ListingStatus::Active);

    $other = Maker::forceCreate(['status' => Maker::ACTIVE, 'name' => 'Other', 'mobile' => '9876509999', 'craft' => 'x', 'state' => 'Bihar', 'source' => 'admin', 'tax_model' => 'unregistered_handmade', 'pin_hash' => Hash::make('482915'), 'pin_must_change' => false, 'pin_set_at' => now()->subDay()]);
    expect(fn () => $svc->setPieces($other, $link, 1))->toThrow(NotFoundHttpException::class);
});

test('the maker\'s product pages answer only while switched on and signed in', function () {
    config(['makers.enabled' => false]);
    $this->get('/maker/products')->assertNotFound();

    a4bOn();
    $this->get(route('maker.products'))->assertRedirect(route('maker.login'));
});

test('a payout below the lowest allowed is refused on the maker\'s page, in their language', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand] = a4bShop();
    $link = a4bLive(app(MakerSubmissionService::class)->approve(a4bSent($maker, $craft), a4bAdmin(), 'own', $brand->id));
    a4bSignIn($maker);

    Livewire::test('pages::maker.on-sale', ['link' => $link->id])->set('newPayout', '10')->call('changePayout')
        ->assertHasErrors('payout')->assertSee('यह बहुत कम है।');
    expect(MakerPayoutChange::count())->toBe(0);
});

// ---- A4c: orders to make and money ----

test('the maker sees what to make and by when, marks it being made and sent, never sees the customer', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand, 'house' => $house] = a4bShop();
    $house->update(['pickup_address_line1' => 'Plot 12, Sector 24', 'pickup_city' => 'Faridabad', 'pickup_state' => 'Haryana', 'pickup_postal_code' => '121005']);
    $admin = a4bAdmin();
    $link = a4bLive(app(MakerSubmissionService::class)->approve(a4bSent($maker, $craft), $admin, 'own', $brand->id));
    $po = app(MakerPurchaseService::class)->raiseForStock($link, 4, $admin->id);
    a4bSignIn($maker);
    session()->put('maker_lang', 'en');

    expect($po->sendBy()->toDateString())->toBe($po->created_at->copy()->addDays(3)->toDateString()); // 3 days to make one

    Livewire::test('pages::maker.orders')->assertSee('4 × Sikki grass Om wall frame')->assertSee('Send by')->assertSee('Make this');

    $page = Livewire::test('pages::maker.order', ['purchaseOrder' => $po->id])
        ->assertSee('Plot 12, Sector 24')->assertSee('You get ₹'.number_format($po->total_paise / 100, $po->total_paise % 100 === 0 ? 0 : 2))
        ->call('markMaking')->assertHasNoErrors();
    expect($po->fresh())->status->toBe('in_production')->updated_by->toBe('maker');

    $page->call('markSent')->assertHasErrors('mark')->assertSee('Write the courier name.');
    $page->set('courier', 'India Post')->set('tracking', 'EE123456789IN')->call('markSent')->assertHasNoErrors();
    expect($po->fresh())->status->toBe('dispatched')->courier_name->toBe('India Post')->tracking_number->toBe('EE123456789IN')->dispatched_at->not->toBeNull();

    // Once sent, the maker can't change it any more
    expect(fn () => app(MakerPurchaseService::class)->markByMaker($maker, $po->fresh(), 'in_production'))->toThrow(DomainException::class, 'not_editable');

    // Admin sees who marked it and the courier
    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.purchase-order-show', ['purchaseOrder' => $po])
        ->assertSee('marked by the maker')->assertSee('India Post')->assertSee('EE123456789IN');
});

test('the maker sees their money entry by entry and downloads only their own vouchers and debit notes', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand] = a4bShop();
    $admin = a4bAdmin();
    $purchases = app(MakerPurchaseService::class);
    $link = a4bLive(app(MakerSubmissionService::class)->approve(a4bSent($maker, $craft), $admin, 'own', $brand->id));
    $po = $purchases->raiseForStock($link, 2, $admin->id);
    $purchases->moveTo($po, 'received');
    $purchases->moveTo($po->fresh(), 'qc_passed');
    $return = $purchases->recordReturn($po->fresh()->lines->first(), 1, $admin->id, 'Customer return');
    a4bSignIn($maker);
    session()->put('maker_lang', 'en');

    $po->refresh();
    Livewire::test('pages::maker.money')
        ->assertSee('Bought: '.$po->number)->assertSee('Returned by a customer')
        ->assertSee($po->voucher_number)->assertSee($return->document_number);

    $this->actingAs($maker, 'maker')->withSession([EnsureMakerSignedIn::SESSION_PIN => $maker->pin_set_at?->getTimestamp(), 'maker_lang' => 'en']);
    Auth::shouldUse('web');
    $this->get(route('maker.voucher', $po->id))->assertOk()->assertSee($po->voucher_number)->assertSee(route('maker.money'), false);
    $this->get(route('maker.debit-note', $return->id))->assertOk()->assertSee($return->document_number);

    $other = Maker::forceCreate(['status' => Maker::ACTIVE, 'name' => 'Other', 'mobile' => '9876509999', 'craft' => 'x', 'state' => 'Bihar', 'source' => 'admin', 'tax_model' => 'unregistered_handmade', 'pin_hash' => Hash::make('482915'), 'pin_must_change' => false, 'pin_set_at' => now()->subDay()]);
    $this->actingAs($other, 'maker')->withSession([EnsureMakerSignedIn::SESSION_PIN => $other->pin_set_at?->getTimestamp()]);
    Auth::shouldUse('web');
    $this->get(route('maker.voucher', $po->id))->assertNotFound();
    $this->get(route('maker.debit-note', $return->id))->assertNotFound();
    $this->get(route('maker.orders.show', $po->id))->assertNotFound();
});

test('what the maker writes for customers must be in English letters', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft] = a4bShop();
    $svc = app(MakerSubmissionService::class);

    expect(MakerSubmissionService::isEnglish('Sikki grass Om frame, 4 x 4 inch – ₹499!'))->toBeTrue()
        ->and(MakerSubmissionService::isEnglish('सिक्की घास ॐ फ़्रेम'))->toBeFalse()
        ->and(MakerSubmissionService::isEnglish('Sikki ॐ frame'))->toBeFalse()
        ->and(MakerSubmissionService::isEnglish(null))->toBeTrue();

    $s = $svc->saveDraft($maker, null, [
        'title' => 'सिक्की घास ॐ वॉल फ़्रेम', 'description' => 'Golden sikki grass on black cloth, framed, made by hand.',
        'vertical_id' => $craft->id, 'weight_grams' => 400, 'pieces_per_month' => 20, 'days_to_make' => 3, 'asked_payout_paise' => 50000, 'made_by_hand' => true,
    ], [UploadedFile::fake()->image('a.jpg', 800, 800), UploadedFile::fake()->image('b.jpg', 800, 800), UploadedFile::fake()->image('c.jpg', 800, 800)]);
    expect($svc->submit($maker, $s))->toBe(['need_english'])->and($s->fresh()->status)->toBe('draft');

    $s->update(['title' => 'Sikki grass Om wall frame', 'material' => 'सिक्की घास']);
    expect($svc->submit($maker, $s->fresh()))->toBe(['need_english']);
    $s->update(['material' => 'Sikki grass on cloth']);
    expect($svc->submit($maker, $s->fresh()))->toBe([]);

    a4bSignIn($maker);
    session()->put('maker_lang', 'hi');
    Livewire::test('pages::maker.product-form')->assertSee('अंग्रेज़ी (English) में लिखें');

    // Admin edits are held to the same rule
    expect(fn () => $svc->editByAdmin($s->fresh(), ['title' => 'सिक्की फ़्रेम']))->toThrow(DomainException::class, 'English');
});

// ---- A5b: the artisan's pickup address ----

test('the artisan sets their pickup address in English; it is checked, stored encrypted and shown on their home page', function () {
    a4bOn();
    ['maker' => $maker] = a4bShop();
    a4bSignIn($maker);
    session()->put('maker_lang', 'hi');

    // Prefilled from what we know, and not complete yet
    $page = Livewire::test('pages::maker.pickup')
        ->assertSet('address.pickup_name', 'Mithila Sikki Kala')->assertSet('address.pickup_district', 'Darbhanga')
        ->assertSet('address.pickup_state', 'Bihar')->assertSet('address.pickup_phone', '9876501234')
        ->assertSee('पता अंग्रेज़ी (English) अक्षरों में लिखें');
    expect($maker->fresh()->hasPickupAddress())->toBeFalse();

    $page->set('address.pickup_address', 'गाँव रामपुर')->set('address.pickup_city', 'Darbhanga')->set('address.pickup_pincode', '84600')
        ->call('save')->assertHasErrors(['address.pickup_address', 'address.pickup_pincode'])
        ->assertSee('अंग्रेज़ी (English) अक्षरों में लिखें।')->assertSee('6 अंकों का पिन कोड लिखें।');

    $page->set('address.pickup_address', 'House 12, Rampur Tola, near Durga Mandir')->set('address.pickup_landmark', 'Opposite the primary school')
        ->set('address.pickup_pincode', '846004')->set('address.pickup_phone', '+91 98765 01234')
        ->call('save')->assertHasNoErrors()->assertRedirect(route('maker.home'));

    $maker->refresh();
    expect($maker->hasPickupAddress())->toBeTrue()->and($maker->pickup_phone)->toBe('9876501234')->and($maker->pickup_pincode)->toBe('846004')
        ->and($maker->pickup_updated_at)->not->toBeNull()
        ->and($maker->pickupAddressLine())->toBe('House 12, Rampur Tola, near Durga Mandir, Opposite the primary school, Darbhanga, Darbhanga, Bihar, 846004');
    // The street and phone are not stored as typed
    $raw = DB::table('makers')->where('id', $maker->id)->first();
    expect($raw->pickup_address)->not->toContain('Rampur')->and($raw->pickup_phone)->not->toContain('98765');

    Livewire::test('pages::maker.me')->assertSeeHtml('data-test="maker-pickup-card"')->assertSee('House 12, Rampur Tola');
});

test('admin can correct the pickup address; withdrawing consent removes it', function () {
    a4bOn();
    ['maker' => $maker] = a4bShop();
    $admin = a4bAdmin();
    app(MakerService::class)->savePickupAddress($maker, [
        'pickup_name' => 'Sita Devi', 'pickup_address' => 'House 12, Rampur Tola', 'pickup_city' => 'Darbhanga', 'pickup_district' => 'Darbhanga',
        'pickup_state' => 'Bihar', 'pickup_pincode' => '846004', 'pickup_phone' => '9876501234',
    ]);

    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.show', ['maker' => $maker->fresh()])
        ->assertSeeHtml('data-test="maker-pickup-admin"')->assertSet('pickup.pickup_pincode', '846004')
        ->set('pickup.pickup_pincode', '846005')->call('savePickup')->assertHasNoErrors();
    expect($maker->fresh()->pickup_pincode)->toBe('846005');

    app(MakerService::class)->withdraw($maker->fresh(), 'phone_call', $admin->id);
    expect($maker->fresh()->hasPickupAddress())->toBeFalse()->and($maker->fresh()->pickup_address)->toBeNull();
});

// ---- A5c: shipping from the artisan ----

/**
 * A live maker product (from A4b/A5a), a plain product of the same seller, the maker shipping from their own address
 * in Darbhanga, and a customer in Bihar. Placing the order is left to the test.
 *
 * @return array{maker: Maker, link: MakerListing, plain: Listing, house: SellerProfile, customer: User, address: CustomerAddress}
 */
function a5cShop(bool $shipsDirect = true): array
{
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand, 'house' => $house] = a4bShop();
    $house->update(['pickup_address_line1' => 'Plot 12, Sector 24', 'pickup_city' => 'Faridabad', 'pickup_state' => 'Haryana', 'pickup_postal_code' => '121005', 'legal_name' => 'Origin Items Pvt Ltd']);
    app(MakerService::class)->savePickupAddress($maker, [
        'pickup_name' => 'Sita Devi', 'pickup_address' => 'House 12, Rampur Tola', 'pickup_city' => 'Darbhanga', 'pickup_district' => 'Darbhanga',
        'pickup_state' => 'Bihar', 'pickup_pincode' => '846004', 'pickup_phone' => '9876501234',
    ]);
    $maker->forceFill(['ships_from_own_address' => $shipsDirect])->save();
    $link = a4bLive(app(MakerSubmissionService::class)->approve(a4bSent($maker->fresh(), $craft), a4bAdmin(), 'own', $brand->id));

    // A plain product of the same seller, shipped from its own warehouse
    $plainProduct = Product::create(['vertical_id' => $craft->id, 'brand_id' => $brand->id, 'title' => 'Brass diya', 'description' => 'A lamp', 'created_by' => $house->id, 'qc_status' => ProductQcStatus::Approved]);
    $plainVariant = ProductVariant::create(['product_id' => $plainProduct->id, 'variant_attributes' => [], 'qc_status' => VariantQcStatus::Approved, 'weight' => 0.3]);
    $plain = Listing::create(['seller_profile_id' => $house->id, 'product_variant_id' => $plainVariant->id, 'sku' => 'DIYA-1', 'mrp' => 49900, 'selling_price' => 49900, 'stock' => 10, 'status' => ListingStatus::Active]);

    $customer = User::factory()->create();
    $address = CustomerAddress::create([
        'user_id' => $customer->id, 'name' => 'Ravi K', 'phone' => '9876543210', 'pincode' => '800001', 'locality' => 'Boring Road',
        'address_line' => 'Flat 2', 'city' => 'Patna', 'state' => 'Bihar', 'type' => 'home', 'is_default' => true,
    ]);

    return ['maker' => $maker->fresh(), 'link' => $link->fresh(), 'plain' => $plain, 'house' => $house->fresh(), 'customer' => $customer, 'address' => $address];
}

function a5cPlace(array $shop): Order
{
    $lines = [['listing_id' => $shop['link']->listing_id, 'qty' => 1], ['listing_id' => $shop['plain']->id, 'qty' => 1]];
    $total = $shop['link']->listing->selling_price + $shop['plain']->selling_price;

    return app(OrderService::class)->place(new PlaceOrderData(
        userId: $shop['customer']->id, addressId: $shop['address']->id, paymentMethod: 'cash_on_delivery',
        lines: $lines, expectedTotal: $total, idempotencyKey: (string) Str::ulid(),
    ));
}

test('a maker shipping from their own address gets their own package, collected from them and invoiced from the seller', function () {
    a4bOn();
    $shop = a5cShop();
    $order = a5cPlace($shop);

    $packages = $order->sellerOrders()->withoutGlobalScopes()->get();
    expect($packages)->toHaveCount(2)->and($packages->pluck('seller_profile_id')->unique()->all())->toBe([$shop['house']->id]);
    $makerPackage = $packages->first(fn ($so) => $so->items->pluck('listing_id')->contains($shop['link']->listing_id));
    $plainPackage = $packages->first(fn ($so) => $so->id !== $makerPackage->id);

    $pickup = $makerPackage->sellerSnapshot()->pickup;
    expect($pickup->city)->toBe('Darbhanga')->and($pickup->state)->toBe('Bihar')->and($pickup->postalCode)->toBe('846004')
        ->and($pickup->contactName)->toBe('Sita Devi')->and($pickup->contactPhone)->toBe('9876501234')
        ->and($makerPackage->sellerSnapshot()->pickupAddressDto()->phone)->toBe('9876501234')
        ->and($plainPackage->sellerSnapshot()->pickup->city)->toBe('Faridabad');
    // The courier phone is not stored as typed
    expect(json_encode($makerPackage->getRawOriginal('seller_snapshot')))->not->toContain('9876501234');

    // The bill is the seller's, from Haryana: IGST to a customer in Bihar, though the parcel leaves from Bihar
    expect($makerPackage->invoiceSupplier()['state'])->toBe('Haryana')->and($makerPackage->invoiceSupplier()['legal_name'])->toBe('Origin Items Pvt Ltd')
        ->and($makerPackage->isInterStateSupply())->toBeTrue();

    // One purchase order for that package, shipped by the maker
    $po = MakerPurchaseOrder::sole();
    expect($po->ships_direct)->toBeTrue()->and($po->seller_order_id)->toBe((string) $makerPackage->id);
});

test('the artisan prints the label and invoice of their package, hands it over, and the purchase is booked when it ships', function () {
    a4bOn();
    $shop = a5cShop();
    $order = a5cPlace($shop);
    $po = MakerPurchaseOrder::sole();
    $package = SellerOrder::withoutGlobalScopes()->findOrFail($po->seller_order_id);
    a4bSignIn($shop['maker']);
    session()->put('maker_lang', 'en');

    Livewire::test('pages::maker.order', ['purchaseOrder' => $po->id])
        ->assertSee('Pack it and hand it to the courier')->assertSeeHtml('data-test="maker-label-waiting"')->assertDontSeeHtml('data-test="maker-send-to"');

    // The seller books the courier: the label is saved and the invoice issued
    $labels = new class implements PackageLabelLookupInterface
    {
        public function hasSavedLabel(string $sellerOrderId): bool
        {
            return true;
        }

        public function savedLabel(string $sellerOrderId): ?string
        {
            return '%PDF-label-'.$sellerOrderId;
        }
    };
    app()->instance(PackageLabelLookupInterface::class, $labels);
    app(SellerOrderFulfillmentService::class)->getOrCreateInvoiceNumber((string) $package->id);

    Livewire::test('pages::maker.order', ['purchaseOrder' => $po->id])
        ->assertSeeHtml('data-test="maker-label"')->assertSeeHtml('data-test="maker-invoice"')
        ->call('markSent')->assertHasNoErrors(); // no courier name needed: it is on the label
    expect($po->fresh()->status)->toBe('dispatched');

    $this->actingAs($shop['maker'], 'maker')->withSession([EnsureMakerSignedIn::SESSION_PIN => $shop['maker']->pin_set_at?->getTimestamp(), 'maker_lang' => 'en']);
    Auth::shouldUse('web');
    $this->get(route('maker.package-label', $po->id))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertSee('%PDF-label-'.$package->id, false);
    $this->get(route('maker.package-invoice', $po->id))->assertOk()->assertSee('Origin Items Pvt Ltd')->assertSee($package->fresh()->invoice_number);

    // Shipped (courier pickup scan or the seller): bought now, payment held
    app(OrderService::class)->transitionSellerOrderStatus($package->fresh(), SellerOrderStatus::Shipped, 'shipping_service', 0, null, 'Ekart', 'EK123');
    $po->refresh();
    expect($po->status)->toBe('qc_passed')->and($po->voucher_number)->not->toBeNull()
        ->and(MakerLedgerEntry::where('purchase_order_id', $po->id)->value('status'))->toBe('on_hold');

    // Another maker cannot open it
    $other = Maker::forceCreate(['status' => Maker::ACTIVE, 'name' => 'Other', 'mobile' => '9876509999', 'craft' => 'x', 'state' => 'Bihar', 'source' => 'admin', 'tax_model' => 'unregistered_handmade', 'pin_hash' => Hash::make('482915'), 'pin_must_change' => false, 'pin_set_at' => now()->subDay()]);
    $this->actingAs($other, 'maker')->withSession([EnsureMakerSignedIn::SESSION_PIN => $other->pin_set_at?->getTimestamp()]);
    Auth::shouldUse('web');
    $this->get(route('maker.package-label', $po->id))->assertNotFound();
    $this->get(route('maker.package-invoice', $po->id))->assertNotFound();
});

test('with the switch off the maker\'s products ship with the seller as before', function () {
    a4bOn();
    $shop = a5cShop(shipsDirect: false);
    $order = a5cPlace($shop);

    expect($order->sellerOrders()->withoutGlobalScopes()->count())->toBe(1);
    $po = MakerPurchaseOrder::sole();
    expect($po->ships_direct)->toBeFalse()->and($po->seller_order_id)->toBeNull();
});

test('admin switches a maker to ship from their own address only once their pickup address is saved', function () {
    a4bOn();
    ['maker' => $maker] = a4bShop();
    $admin = a4bAdmin();

    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.show', ['maker' => $maker])
        ->set('shipsFromOwnAddress', true)->call('saveShipping')->assertHasErrors('shipsFromOwnAddress');
    expect($maker->fresh()->ships_from_own_address)->toBeFalse();

    app(MakerService::class)->savePickupAddress($maker, [
        'pickup_name' => 'Sita Devi', 'pickup_address' => 'House 12, Rampur Tola', 'pickup_city' => 'Darbhanga',
        'pickup_state' => 'Bihar', 'pickup_pincode' => '846004', 'pickup_phone' => '9876501234',
    ]);
    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.show', ['maker' => $maker->fresh()])
        ->set('shipsFromOwnAddress', true)->call('saveShipping')->assertHasNoErrors();
    expect($maker->fresh()->ships_from_own_address)->toBeTrue();
});

// ---- Shipping on the box size (charged weight) ----

test('a maker piece pays shipping on its box size when that weighs more than the piece', function () {
    expect(PayoutCalculator::chargedKg(1.2, ['length' => 55, 'width' => 70, 'height' => 7]))->toBe(5.39)
        ->and(PayoutCalculator::chargedKg(0.4, null))->toBe(0.4)
        ->and(PayoutCalculator::chargedKg(0.4, ['length' => 20, 'width' => 20, 'height' => 4]))->toBe(0.4)
        ->and(PayoutCalculator::chargedKg(null, ['length' => 30, 'width' => 30, 'height' => 10]))->toBe(1.8)
        ->and(PayoutCalculator::chargedKg(null, null))->toBeNull();

    // Owner's live rates: ₹100 up to 2 kg, +₹20 per 500 g
    $settings = new MakerSetting(['shipping_slabs' => [['up_to_grams' => 2000, 'paise' => 10000]], 'extra_per_500g_paise' => 2000]);
    $calc = new PayoutCalculator($settings);
    expect($calc->shipping(1200, $settings))->toBe(10000)          // the piece alone
        ->and($calc->shipping(5390, $settings))->toBe(10000 + 7 * 2000); // its box
});

test('the artisan gives the packed box; pricing, review and the seller\'s product all use it', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand] = a4bShop();
    MakerSetting::query()->update(['shipping_slabs' => [['up_to_grams' => 2000, 'paise' => 10000]], 'extra_per_500g_paise' => 2000]);
    $svc = app(MakerSubmissionService::class);

    $light = a4bSent($maker->fresh(), $craft);
    $priceLight = $svc->priceForAsked($light);

    // The same piece in a big flat box: charged as 5.39 kg, so the customer price must cover more shipping
    $svc->setPackingByAdmin($light, ['weight_grams' => 1200, 'box_length_cm' => 55, 'box_width_cm' => 70, 'box_height_cm' => 7]);
    $big = $light->fresh();
    expect($big->chargedKg())->toBe(5.39)
        ->and($svc->breakdownAt($big, 99900)['shipping'])->toBe(24000)
        ->and($svc->priceForAsked($big))->toBeGreaterThan($priceLight);

    // Admin sees it on the review page
    Livewire::actingAs(a4bAdmin(), 'admin')->test('pages::admin.makers.product-review', ['submission' => $big])
        ->assertSeeHtml('data-test="submission-box"')->assertSee('55 × 70 × 7 cm')->assertSee('5.39 kg');

    // On approval the box goes onto the seller's product
    $link = $svc->approve($big->fresh(), a4bAdmin(), 'own', $brand->id);
    expect($link->listing->variant->dimensions)->toBe(['length' => 55, 'width' => 70, 'height' => 7]);
});

/** A full set of the maker's fields, as the form sends them */
function a4bFields(MakerSubmission $s, array $changes = []): array
{
    return [...[
        'title' => $s->title, 'description' => $s->description, 'vertical_id' => $s->vertical_id, 'size' => $s->size, 'material' => $s->material,
        'weight_grams' => $s->weight_grams, 'box_length_cm' => $s->box_length_cm, 'box_width_cm' => $s->box_width_cm, 'box_height_cm' => $s->box_height_cm,
        'pieces_per_month' => $s->pieces_per_month, 'days_to_make' => $s->days_to_make, 'asked_payout_paise' => $s->asked_payout_paise, 'made_by_hand' => true,
    ], ...$changes];
}

test('before it goes live the maker can still edit; a new price, weight, box or type after pricing is reviewed again', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft] = a4bShop();
    $svc = app(MakerSubmissionService::class);
    $admin = a4bAdmin();

    // Waiting for review: saved, stays in the queue, admin sees it was edited
    $s = a4bSent($maker, $craft);
    $svc->saveDraft($maker, $s, a4bFields($s, ['title' => 'Sikki Om frame, golden']));
    $s->refresh();
    expect($s->status)->toBe('submitted')->and($s->title)->toBe('Sikki Om frame, golden')->and($s->edited_after_send_at)->not->toBeNull();
    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.product-review', ['submission' => $s])->assertSeeHtml('data-test="edited-after-send"');

    // Priced: words only keep the price; a new payout clears it and sends it back
    $svc->setMarketPrice($s, $admin->id, 99900);
    $svc->saveDraft($maker, $s->fresh(), a4bFields($s->fresh(), ['description' => 'Golden sikki grass on black cloth, in a wooden frame, made by hand.']));
    expect($s->fresh())->status->toBe('priced')->market_price_paise->toBe(99900);

    a4bSignIn($maker);
    session()->put('maker_lang', 'en');
    Livewire::test('pages::maker.product-form', ['submission' => $s->id])
        ->assertSeeHtml('data-test="maker-edit-priced"')->assertSeeHtml('data-test="maker-save-changes"')
        ->set('payout', '650')->call('save')->assertHasNoErrors()->assertSee('Khilauna will look at it again');
    expect($s->fresh())->status->toBe('submitted')->market_price_paise->toBeNull()->maker_choice->toBeNull()->asked_payout_paise->toBe(65000);

    // A box that weighs more after answering also goes back
    $svc->setMarketPrice($s->fresh(), $admin->id, 99900);
    $svc->answer($maker, $s->fresh(), 'market');
    $svc->saveDraft($maker, $s->fresh(), a4bFields($s->fresh(), ['box_length_cm' => 40, 'box_width_cm' => 30, 'box_height_cm' => 10]));
    expect($s->fresh())->status->toBe('submitted')->market_price_paise->toBeNull();
});

test('sent to the seller: changes go onto the draft product, the price follows the box, the type stays', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'other' => $other, 'brand' => $brand] = a4bShop();
    $svc = app(MakerSubmissionService::class);
    $link = $svc->approve(a4bSent($maker, $craft, 600), a4bAdmin(), 'own', $brand->id);
    $s = MakerSubmission::sole();
    // On their home page it opens the form while it is with the seller, the on-sale page once live
    a4bSignIn($maker);
    Livewire::test('pages::maker.home')->assertSeeHtml('href="'.route('maker.products.edit', $s->id).'"');
    $priceBefore = $link->listing->selling_price;
    $oldImage = $link->listing->variant->product->images()->first()->path;

    $svc->saveDraft($maker, $s, a4bFields($s, [
        'title' => 'Sikki Om frame, golden', 'box_length_cm' => 40, 'box_width_cm' => 30, 'box_height_cm' => 10,
        'vertical_id' => $other->id, 'asked_payout_paise' => 90000,
    ]), [UploadedFile::fake()->image('d.jpg', 800, 800)]);

    $s->refresh();
    $link->refresh();
    $product = $link->listing->variant->product->fresh();
    $agreed = $link->agreed_payout_paise;
    expect($s->status)->toBe('sent_to_seller')->and($s->vertical_id)->toBe($craft->id)
        // A higher payout waits for Khilauna's OK; what they get stays until then
        ->and($s->asked_payout_paise)->toBe(90000)->and(MakerPayoutChange::sole()->status)->toBe('waiting')
        ->and(MakerPayoutChange::sole()->new_payout_paise)->toBe(90000)
        ->and($product->title)->toBe('Sikki Om frame, golden')
        ->and($link->listing->variant->dimensions)->toBe(['length' => 40, 'width' => 30, 'height' => 10])
        ->and($product->images()->count())->toBe(4)->and(Storage::disk('public')->exists($oldImage))->toBeFalse()
        // 2.4 kg charged instead of 0.4 kg: a higher price keeps what Khilauna agreed to pay
        ->and($link->listing->selling_price)->toBeGreaterThan($priceBefore)
        ->and(app(MakerProductService::class)->breakdownFor($link->listing)['payout'])->toBeGreaterThanOrEqual($link->agreed_payout_paise);

    session()->put('maker_lang', 'en');
    Livewire::test('pages::maker.product-form', ['submission' => $s->id])
        ->assertSeeHtml('data-test="maker-waiting-change"')->assertSee('Waiting for Khilauna\'s OK: ₹900');

    // 10% lower: applied at once, the draft's price drops; that is the second change today
    $lower = (int) round($agreed * 0.9);
    $priceNow = $link->listing->selling_price;
    $svc->saveDraft($maker, $s->fresh(), a4bFields($s->fresh(), ['asked_payout_paise' => $lower]));
    $link->refresh();
    expect($link->agreed_payout_paise)->toBe($lower)->and($link->listing->selling_price)->toBeLessThan($priceNow)
        ->and(MakerPayoutChange::where('status', 'applied')->count())->toBe(1)->and(MakerPayoutChange::where('status', 'waiting')->count())->toBe(0);
    expect(fn () => $svc->saveDraft($maker, $s->fresh(), a4bFields($s->fresh(), ['asked_payout_paise' => $lower - 1000])))->toThrow(DomainException::class, 'payout_limit_today');
    expect($s->fresh()->asked_payout_paise)->toBe($lower);
});

test('a live product is locked until admin opens it; the maker\'s new words and photos wait in product QC, still on sale', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand] = a4bShop();
    $svc = app(MakerSubmissionService::class);
    $admin = a4bAdmin();
    $link = a4bLive($svc->approve(a4bSent($maker, $craft, 600), $admin, 'own', $brand->id));
    $s = MakerSubmission::sole();
    expect($s->status)->toBe('approved')->and($s->canEdit())->toBeFalse();
    a4bSignIn($maker);
    Livewire::test('pages::maker.home')->assertSeeHtml('href="'.route('maker.on-sale', $link->id).'"');
    expect(fn () => $svc->saveDraft($maker, $s, a4bFields($s, ['title' => 'New title here'])))->toThrow(DomainException::class, 'not_editable');

    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.product-review', ['submission' => $s])
        ->assertSeeHtml('data-test="unlock-form"')
        ->set('unlockNote', 'Add a photo of the back')->call('unlockEdit')->assertHasNoErrors()->assertSeeHtml('data-test="edit-unlocked"');
    expect($s->fresh()->unlockedLive())->toBeTrue();

    a4bSignIn($maker);
    session()->put('maker_lang', 'en');
    $priceBefore = $link->listing->selling_price;
    Livewire::test('pages::maker.product-form', ['submission' => $s->id])
        ->assertSeeHtml('data-test="maker-unlocked"')->assertSee('Add a photo of the back')
        ->set('weightGrams', '5000') // fixed once live: not kept
        ->set('title', 'Sikki grass Om frame, golden')
        ->set('newPhotos', [UploadedFile::fake()->image('back.jpg', 800, 800)])
        ->call('send')->assertHasNoErrors()->assertRedirect(route('maker.products'));

    $s->refresh();
    $product = $link->listing->variant->product->fresh();
    expect($s->unlockedLive())->toBeFalse()->and($s->weight_grams)->toBe(400)
        ->and($product->qc_status)->toBe(ProductQcStatus::Approved)->and($product->edit_pending)->toBeTrue()
        ->and($product->title)->toBe('Sikki grass Om wall frame')->and($product->pending_changes['title'])->toBe('Sikki grass Om frame, golden')
        ->and($product->images()->where('status', 'pending_add')->count())->toBe(4)
        ->and($product->images()->where('status', 'pending_remove')->count())->toBe(3)
        ->and($link->fresh()->listing->status)->toBe(ListingStatus::Active)->and($link->fresh()->listing->selling_price)->toBe($priceBefore);
    expect(fn () => $svc->saveDraft($maker, $s, a4bFields($s)))->toThrow(DomainException::class, 'not_editable');

    // Admin can't open it again while those changes wait in QC
    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.product-review', ['submission' => $s])->assertSeeHtml('data-test="edit-in-qc"');
    expect(fn () => $svc->unlockForEdit($s->fresh(), $admin->id))->toThrow(DomainException::class, 'waiting in product QC');

    // QC approves: the new words and photos are on sale
    $product->approve($admin);
    expect($product->fresh()->title)->toBe('Sikki grass Om frame, golden')->and($product->images()->count())->toBe(4);
});

test('admin can close a live product for changes again', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand] = a4bShop();
    $svc = app(MakerSubmissionService::class);
    $admin = a4bAdmin();
    a4bLive($svc->approve(a4bSent($maker, $craft), $admin, 'own', $brand->id));
    $s = MakerSubmission::sole();

    $svc->unlockForEdit($s, $admin->id);
    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.product-review', ['submission' => $s->fresh()])->call('lockEdit')->assertHasNoErrors();
    expect($s->fresh()->canEdit())->toBeFalse();
});

test('the maker app: five tabs, a home with four numbers and what needs them, and a Me tab', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand] = a4bShop();
    $svc = app(MakerSubmissionService::class);
    $admin = a4bAdmin();
    a4bSignIn($maker);
    session()->put('maker_lang', 'en');

    // Nothing yet: their pickup address is what needs them
    Livewire::test('pages::maker.home')->assertSeeHtml('data-test="maker-tiles"')->assertSeeHtml('data-test="maker-todo-pickup"');

    // A draft to finish, one priced to answer, one on sale
    $draft = $svc->saveDraft($maker, null, ['title' => 'Sikki fish']);
    $priced = a4bSent($maker, $craft);
    $svc->setMarketPrice($priced, $admin->id, 99900);
    a4bLive($svc->approve(a4bSent($maker, $craft), $admin, 'own', $brand->id));

    $home = Livewire::test('pages::maker.home')
        ->assertSee('Finish and send: Sikki fish')->assertSee('Answer the market price: Sikki grass Om wall frame')
        ->assertSeeHtml('href="'.route('maker.products.edit', $draft->id).'"')->assertSeeHtml('href="'.route('maker.products.edit', $priced->id).'"');
    expect($home->instance()->summary(app(MakerPurchaseService::class))['tiles'])->toMatchArray(['on_sale' => 1, 'to_make' => 0, 'due' => 0]);

    // The page has the tabs, Home lit up, and the maker's own app manifest
    $this->actingAs($maker, 'maker')->withSession([EnsureMakerSignedIn::SESSION_PIN => $maker->pin_set_at?->getTimestamp(), 'maker_lang' => 'en']);
    Auth::shouldUse('web');
    $this->get(route('maker.home'))->assertOk()->assertSee('data-test="maker-tabs"', false)
        ->assertSee('href="/maker.webmanifest"', false)->assertSee('aria-current="page"', false);
    $this->get(route('maker.products.edit', $draft->id))->assertOk()->assertSee('data-test="maker-back"', false)->assertSee('data-test="maker-page-title"', false);
    $this->get(route('maker.me'))->assertOk()->assertSee('data-test="maker-pickup-card"', false)->assertSee('data-test="maker-change-pin"', false)
        ->assertSee('data-test="maker-install"', false)->assertSee('data-test="maker-logout"', false);
    expect(json_decode((string) file_get_contents(public_path('maker.webmanifest')), true))->start_url->toBe('/maker')->display->toBe('standalone');
});

test('the maker app U2: product cards say what is next, the form shows its stage, one "you get", and pieces step up and down', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand] = a4bShop();
    $svc = app(MakerSubmissionService::class);
    $admin = a4bAdmin();
    a4bSignIn($maker);
    session()->put('maker_lang', 'en');

    $sent = a4bSent($maker, $craft, 600);
    Livewire::test('pages::maker.products')->assertSeeHtml('data-test="maker-next-'.$sent->id.'"')
        ->assertSee('Khilauna is checking it. You can still change it.')
        ->assertSeeHtml('src="'.route('maker.photo', [$sent->id, 0]).'"');

    // The form: where it stands, four numbered steps, the sums behind "See how", the button kept in reach
    Livewire::test('pages::maker.product-form', ['submission' => $sent->id])
        ->assertSeeHtml('data-test="maker-progress"')->assertSee('With seller')->assertSee('Size and box')->assertSee('Your price')
        ->assertSee('See how')->assertSeeHtml('data-test="maker-actions"');

    // With the seller: the box starts at what Khilauna agreed, and that is the one "you get" shown
    $link = $svc->approve($sent->fresh(), $admin, 'own', $brand->id);
    $agreed = $link->agreed_payout_paise;
    Livewire::test('pages::maker.product-form', ['submission' => $sent->id])
        ->assertSet('payout', rtrim(rtrim(number_format($agreed / 100, 2, '.', ''), '0'), '.'))
        ->assertSeeHtml('data-test="maker-you-get">'.MakerText::rupees($agreed));

    // On sale: − and + change the pieces ready at once; the details stay one tap away
    $link = a4bLive($link);
    $page = Livewire::test('pages::maker.on-sale', ['link' => $link->id])->assertSeeHtml('data-test="maker-product-details"')
        ->set('pieces', '5')->call('stepPieces', 1)->call('stepPieces', 1);
    expect($link->fresh()->listing->stock)->toBe(7);
    $page->call('stepPieces', -10);
    expect($link->fresh()->listing->stock)->toBe(0);

    // Installable, with an offline page; and the public sign-up page leads makers to sign in
    expect(file_get_contents(public_path('maker-sw.js')))->toContain('maker-offline.html')
        ->and(file_exists(public_path('maker-offline.html')))->toBeTrue();
    Auth::shouldUse('web');
    $this->get(route('makers.sign-up'))->assertOk()->assertSee('data-test="maker-sign-in-link"', false);
});

test('the maker app U3: orders as cards with their steps, money as three cards, and more languages as files', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand] = a4bShop();
    $svc = app(MakerSubmissionService::class);
    $admin = a4bAdmin();
    $link = a4bLive($svc->approve(a4bSent($maker, $craft), $admin, 'own', $brand->id));
    $po = app(MakerPurchaseService::class)->raiseForStock($link, 3, $admin->id);
    a4bSignIn($maker);
    session()->put('maker_lang', 'en');

    Livewire::test('pages::maker.orders')->assertSee('To make now')->assertSeeHtml('data-test="maker-po-'.$po->id.'"')->assertSee('pieces');
    Livewire::test('pages::maker.order', ['purchaseOrder' => $po->id])->assertSeeHtml('data-test="maker-po-progress"')->assertSee('Making');
    Livewire::test('pages::maker.money')->assertSeeHtml('data-test="maker-money-due"')->assertSeeHtml('data-test="maker-money-hold"')
        ->assertSee('Khilauna pays this to your bank.');

    // A language added as a file: its words show, anything it leaves out shows in English
    $dir = sys_get_temp_dir().'/maker-lang-'.uniqid();
    mkdir($dir);
    file_put_contents($dir.'/bn.php', "<?php return ['name' => 'বাংলা', 'words' => ['nav_home' => 'হোম', 'needs_you' => 'আপনার কাজ']];");
    config(['makers.language_path' => $dir]);
    try {
        expect(MakerText::languages())->toBe(['hi' => 'हिन्दी', 'en' => 'English', 'bn' => 'বাংলা']);

        $this->actingAs($maker, 'maker')->withSession([EnsureMakerSignedIn::SESSION_PIN => $maker->pin_set_at?->getTimestamp()]);
        Auth::shouldUse('web');
        $this->post(route('maker.language', 'bn'))->assertRedirect();
        expect($maker->fresh()->language)->toBe('bn');
        $this->get(route('maker.home'))->assertOk()->assertSee('আপনার কাজ')->assertSee('হোম')
            ->assertSee('Pieces to make') // not translated yet: English
            ->assertSee('data-test="maker-language-menu"', false);
        $this->get(route('maker.me'))->assertOk()->assertSee('data-test="maker-me-language-hi"', false);

        // A code nobody added falls back to Hindi
        $this->post(route('maker.language', 'zz'))->assertRedirect();
        expect($maker->fresh()->language)->toBe('hi');
    } finally {
        @unlink($dir.'/bn.php');
        @rmdir($dir);
    }
});

test('makers add photos with the camera or from the phone, and reach the shop from their app', function () {
    a4bOn();
    ['maker' => $maker] = a4bShop();
    a4bSignIn($maker);
    session()->put('maker_lang', 'en');

    Livewire::test('pages::maker.product-form')
        ->assertSeeHtml('data-test="maker-photos-camera"')->assertSee('Take a photo')
        ->assertSeeHtml('data-test="maker-photos"')->assertSee('Choose from phone');
    // The gallery one is not tied to the camera, so the phone offers its pictures and files
    expect(Livewire::test('pages::maker.product-form')->html())->toMatch('/<input type="file" wire:model="newPhotos" multiple accept="[^"]+" class="sr-only" data-test="maker-photos"/');

    Livewire::test('pages::maker.me')->assertSeeHtml('data-test="maker-open-shop"')->assertSeeHtml('href="'.route('home').'"');
});

test('the maker picks the main photo: it goes first, and onto the product while it is with the seller', function () {
    a4bOn();
    ['maker' => $maker, 'craft' => $craft, 'brand' => $brand] = a4bShop();
    $svc = app(MakerSubmissionService::class);
    $sent = a4bSent($maker, $craft);
    [$first, $second, $third] = $sent->photoList();
    a4bSignIn($maker);
    session()->put('maker_lang', 'en');

    Livewire::test('pages::maker.product-form', ['submission' => $sent->id])
        ->assertSeeHtml('data-test="maker-main-photo"')->assertSeeHtml('data-test="maker-make-main-2"')
        ->call('setMainPhoto', 2)->assertHasNoErrors();
    expect($sent->fresh()->photoList())->toBe([$third, $first, $second]);

    // With the seller: the draft product's first (main) photo is the maker's new main one
    $link = $svc->approve($sent->fresh(), a4bAdmin(), 'own', $brand->id);
    $product = $link->listing->variant->product;
    $svc->setMainPhoto($maker, $sent->fresh(), 1);
    $main = $product->images()->where('is_primary', true)->sole();
    expect($sent->fresh()->photoList()[0])->toBe($first)
        ->and(Storage::disk('public')->get($main->path))->toBe(Storage::disk('local')->get($first))
        ->and($product->images()->count())->toBe(3);
});
