<?php

use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Insights\InsightsEraser;
use App\Insights\MetaPixel;
use App\Insights\Models\InsightConsent;
use App\Insights\Models\InsightEvent;
use App\Insights\Models\InsightSetting;
use App\Insights\Models\InsightVisitor;
use App\Insights\VisitorTracker;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Orders\Events\OrderPlaced;
use App\Services\CartService;
use App\Services\UpidGenerator;
use App\Support\AdminPermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| Visitor insights T1 (docs/prompts/visitor-insights.md): nothing is recorded without consent; with it, what the
| visitor does is recorded and linked to their account when they sign in.
*/

function insightsOn(array $overrides = []): InsightSetting
{
    return InsightSetting::query()->create(array_merge(['tracking_enabled' => true, 'retention_days' => 180, 'banner_version' => 1], $overrides));
}

/** Gives the current (test) request the cookies a browser that allowed personalisation sends. */
function allowOnThisRequest(?string $visitorId = null): string
{
    $visitorId ??= (string) Str::ulid();
    request()->cookies->set(VisitorTracker::CONSENT_COOKIE, 'all.1');
    request()->cookies->set(VisitorTracker::VISITOR_COOKIE, $visitorId);
    request()->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0');

    return $visitorId;
}

function insightsListing(): Listing
{
    $brand = Brand::create(['name' => 'ToyCraft', 'slug' => 'toycraft-'.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'Toys', 'slug' => 'toys-'.uniqid()]);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'Dolls', 'slug' => 'dolls-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 12]);
    $seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved]);
    $product = Product::create([
        'vertical_id' => $vert->id, 'brand_id' => $brand->id, 'title' => 'Robot Toy', 'slug' => 'robot-toy-'.uniqid(),
        'description' => 'Great toy', 'qc_status' => ProductQcStatus::Approved,
    ]);
    $variant = ProductVariant::create([
        'product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => ['color' => 'black'],
        'attribute_snapshot' => ['color' => ['value' => 'black', 'label' => 'Black']], 'qc_status' => VariantQcStatus::Approved,
    ]);

    return Listing::create([
        'seller_profile_id' => $seller->id, 'product_variant_id' => $variant->id, 'sku' => 'SKU-'.uniqid(),
        'mrp' => 150000, 'selling_price' => 119900, 'stock' => 10, 'status' => ListingStatus::Active,
    ]);
}

test('with tracking off there is no banner and nothing is recorded', function () {
    $this->withCookie(VisitorTracker::CONSENT_COOKIE, 'all.1')
        ->get(route('home'))
        ->assertOk()
        ->assertDontSee('data-test="cookie-banner"', false)
        ->assertDontSee('Cookie choices');

    expect(InsightEvent::count())->toBe(0);
});

test('with tracking on, the banner asks first and nothing is recorded or stored before a choice', function () {
    insightsOn();

    $response = $this->get(route('home'))->assertOk()->assertSee('Allow personalisation')->assertSee('Cookie choices');

    expect(collect($response->headers->getCookies())->map->getName())->not->toContain(VisitorTracker::VISITOR_COOKIE)
        ->and(InsightEvent::count())->toBe(0)
        ->and(InsightVisitor::count())->toBe(0);
});

test('a browser sending Global Privacy Control is not asked and not recorded', function () {
    insightsOn();

    $this->withHeader('Sec-GPC', '1')->get(route('home'))->assertOk()->assertDontSee('x-data="{ open: true }"', false);

    expect(InsightEvent::count())->toBe(0);
});

test('allowing sets the visitor cookie and keeps the consent; a page is then recorded', function () {
    insightsOn();

    $response = $this->from(route('home').'?utm_source=instagram')
        ->withHeader('User-Agent', 'Mozilla/5.0 (iPhone) Mobile Safari')
        ->post(route('insights.consent'), ['choice' => 'all', 'referrer' => 'https://www.google.com/search?q=toys'])
        ->assertRedirect(route('home').'?utm_source=instagram');
    $response->assertCookie(VisitorTracker::CONSENT_COOKIE, 'all.1');
    $visitorId = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === VisitorTracker::VISITOR_COOKIE)?->getValue();
    expect($visitorId)->not->toBeNull();

    $consent = InsightConsent::sole();
    expect($consent->choice)->toBe('all')->and($consent->version)->toBe(1);

    $id = decrypt($visitorId, false);
    $id = str_contains($id, '|') ? explode('|', $id, 2)[1] : $id;
    expect(InsightVisitor::find($id)?->consent_choice)->toBe('all');

    $this->withCookies([VisitorTracker::CONSENT_COOKIE => 'all.1', VisitorTracker::VISITOR_COOKIE => $id])
        ->get(route('home'))
        ->assertOk()
        ->assertDontSee('x-data="{ open: true }"', false);

    $event = InsightEvent::sole();
    $visitor = InsightVisitor::find($id);
    expect($event->type)->toBe('page_view')
        ->and($event->visitor_id)->toBe($id)
        ->and($visitor->referrer)->toBe('https://www.google.com/search')
        ->and($visitor->device)->toBe('mobile')
        ->and($visitor->utm_source)->toBe('instagram')
        ->and($visitor->landing_path)->toBe('/?utm_source=instagram');
});

test('essential only records nothing, and withdrawing stops recording', function () {
    insightsOn();
    $id = (string) Str::ulid();
    InsightVisitor::create(['id' => $id, 'consent_choice' => 'all', 'consent_version' => 1, 'first_seen_at' => now(), 'last_seen_at' => now()]);

    $this->withCookies([VisitorTracker::VISITOR_COOKIE => $id])
        ->post(route('insights.consent'), ['choice' => 'essential'])
        ->assertCookie(VisitorTracker::CONSENT_COOKIE, 'essential.1');

    expect(InsightVisitor::find($id)->consent_choice)->toBe('essential');

    $this->withCookies([VisitorTracker::CONSENT_COOKIE => 'essential.1', VisitorTracker::VISITOR_COOKIE => $id])->get(route('home'))->assertOk();
    expect(InsightEvent::count())->toBe(0);
});

test('a new banner version asks again and stops recording until the visitor chooses', function () {
    insightsOn(['banner_version' => 2]);

    $this->withCookies([VisitorTracker::CONSENT_COOKIE => 'all.1', VisitorTracker::VISITOR_COOKIE => (string) Str::ulid()])
        ->get(route('home'))->assertOk()->assertSee('x-data="{ open: true }"', false);

    expect(InsightEvent::count())->toBe(0);
});

test('bots, admin staff, excluded addresses and the admin and seller areas are not recorded', function () {
    insightsOn(['excluded_ips' => '10.9.8.7']);
    $cookies = [VisitorTracker::CONSENT_COOKIE => 'all.1', VisitorTracker::VISITOR_COOKIE => (string) Str::ulid()];

    $this->withCookies($cookies)->withHeader('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1)')->get(route('home'))->assertOk();
    $this->withCookies($cookies)->withServerVariables(['REMOTE_ADDR' => '10.9.8.7'])->get(route('home'))->assertOk();
    expect(InsightEvent::count())->toBe(0);

    $admin = Admin::factory()->create();
    $this->actingAs($admin, 'admin')->withCookies($cookies)->get(route('home'))->assertOk();
    expect(InsightEvent::count())->toBe(0);

    $tracker = app(VisitorTracker::class);
    foreach (['/seller/products', '/'.config('admin.path', 'admin').'/dashboard', '/livewire/update', '/sitemap.xml'] as $path) {
        app()->instance('request', Request::create($path));
        expect($tracker->isTrackablePage())->toBeFalse();
    }
    app()->instance('request', Request::create('/products'));
    expect($tracker->isTrackablePage())->toBeTrue();
});

test('cart changes, product views and searches are recorded, and signing in links the earlier ones', function () {
    insightsOn();
    $listing = insightsListing();
    $visitorId = allowOnThisRequest();

    $product = $listing->variant->product;
    $browser = [VisitorTracker::CONSENT_COOKIE => 'all.1', VisitorTracker::VISITOR_COOKIE => $visitorId];
    $agent = ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0'];
    Livewire::withCookies($browser)->withHeaders($agent)
        ->test('pages::storefront.product-show', ['slug' => $product->slug, 'upid' => $listing->variant->upid])->assertOk();

    Livewire::withCookies($browser)->withHeaders($agent)->test('pages::storefront.product-index')->set('q', 'robot');
    allowOnThisRequest($visitorId);

    app(CartService::class)->add($listing->id, 2);

    $types = InsightEvent::orderBy('id')->pluck('type')->all();
    expect($types)->toContain('product_view', 'search', 'add_to_cart')
        ->and(InsightEvent::where('type', 'search')->value('search_query'))->toBe('robot')
        ->and(InsightEvent::whereNotNull('user_id')->count())->toBe(0);

    $view = InsightEvent::where('type', 'product_view')->sole();
    expect($view->subject_type)->toBe('product')->and($view->subject_id)->toBe($product->id);

    // Signs in: the next thing recorded links the visitor and back-fills their anonymous events
    $customer = User::factory()->create();
    $this->actingAs($customer);
    app(VisitorTracker::class)->record('page_view');

    expect(InsightVisitor::find($visitorId)->user_id)->toBe($customer->id)
        ->and(InsightEvent::where('visitor_id', $visitorId)->whereNull('user_id')->count())->toBe(0);
});

test('an order placed away from the browser goes to the customer’s last allowed visitor', function () {
    insightsOn();
    $customer = User::factory()->create();
    $id = (string) Str::ulid();
    InsightVisitor::create(['id' => $id, 'user_id' => $customer->id, 'consent_choice' => 'all', 'consent_version' => 1, 'first_seen_at' => now(), 'last_seen_at' => now()]);

    event(new OrderPlaced((string) Str::ulid(), $customer->id, [['listing_id' => 5, 'qty' => 2]], 'cart'));

    $event = InsightEvent::sole();
    expect($event->type)->toBe('order_placed')->and($event->visitor_id)->toBe($id)->and($event->meta['items'])->toBe(2);

    // Withdrawn visitors get nothing
    InsightVisitor::whereKey($id)->update(['consent_choice' => 'essential']);
    event(new OrderPlaced((string) Str::ulid(), $customer->id, [['listing_id' => 5, 'qty' => 1]], 'cart'));
    expect(InsightEvent::count())->toBe(1);
});

test('old data is pruned after the retention period', function () {
    insightsOn(['retention_days' => 30]);
    $old = (string) Str::ulid();
    $recent = (string) Str::ulid();
    InsightVisitor::create(['id' => $old, 'consent_choice' => 'all', 'consent_version' => 1, 'first_seen_at' => now()->subDays(60), 'last_seen_at' => now()->subDays(40)]);
    InsightVisitor::create(['id' => $recent, 'consent_choice' => 'all', 'consent_version' => 1, 'first_seen_at' => now(), 'last_seen_at' => now()]);
    InsightEvent::insert([
        ['visitor_id' => $old, 'type' => 'page_view', 'created_at' => now()->subDays(40)],
        ['visitor_id' => $recent, 'type' => 'page_view', 'created_at' => now()],
    ]);

    $this->artisan('insights:prune')->assertSuccessful();

    expect(InsightEvent::pluck('visitor_id')->all())->toBe([$recent])
        ->and(InsightVisitor::pluck('id')->all())->toBe([$recent]);
});

beforeEach(function () {
    Artisan::call('permissions:sync');
});

test('admin can switch tracking on, and new banner text asks everyone again', function () {
    $admin = Admin::factory()->create();
    $admin->givePermissionTo([AdminPermissions::INSIGHTS_VIEW, AdminPermissions::INSIGHTS_MANAGE]);

    $this->actingAs($admin, 'admin')->get(route('admin.insights.settings'))->assertOk()->assertSee('Visitor Insights');

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.insights.settings')
        ->set('trackingEnabled', true)
        ->set('retentionDays', 90)
        ->set('excludedIps', "1.2.3.4\nnot-an-ip")
        ->call('save')
        ->assertHasErrors('excludedIps')
        ->set('excludedIps', '1.2.3.4')
        ->call('save')
        ->assertHasNoErrors();

    $setting = InsightSetting::sole();
    expect($setting->tracking_enabled)->toBeTrue()->and($setting->retention_days)->toBe(90)->and($setting->banner_version)->toBe(1);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.insights.settings')
        ->set('bannerText', 'We remember what you look at on our own site to suggest toys. Choose below.')
        ->call('save');

    expect(InsightSetting::sole()->banner_version)->toBe(2);
});

test('only admins with the manage permission can change settings or delete data', function () {
    $viewer = Admin::factory()->create();
    $viewer->givePermissionTo(AdminPermissions::INSIGHTS_VIEW);

    Livewire::actingAs($viewer, 'admin')->test('pages::admin.insights.settings')->assertOk()
        ->assertDontSee('Delete a person')
        ->call('save')->assertForbidden();

    $nobody = Admin::factory()->create();
    $this->actingAs($nobody, 'admin')->get(route('admin.insights.settings'))->assertForbidden();
});

test('admin can delete everything recorded about a customer, found by email or phone', function () {
    $admin = Admin::factory()->create();
    $admin->givePermissionTo([AdminPermissions::INSIGHTS_VIEW, AdminPermissions::INSIGHTS_MANAGE]);
    $customer = User::factory()->create(['email' => 'asha@example.com', 'phone' => '+919876543210']);
    $other = (string) Str::ulid();
    $mine = (string) Str::ulid();
    InsightVisitor::create(['id' => $mine, 'user_id' => $customer->id, 'consent_choice' => 'all', 'consent_version' => 1]);
    InsightVisitor::create(['id' => $other, 'consent_choice' => 'all', 'consent_version' => 1]);
    InsightEvent::insert([
        ['visitor_id' => $mine, 'user_id' => null, 'type' => 'page_view', 'created_at' => now()], // before signing in
        ['visitor_id' => $mine, 'user_id' => $customer->id, 'type' => 'product_view', 'created_at' => now()],
        ['visitor_id' => $other, 'user_id' => null, 'type' => 'page_view', 'created_at' => now()],
    ]);
    InsightConsent::create(['visitor_id' => $mine, 'user_id' => $customer->id, 'choice' => 'all', 'version' => 1]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.insights.settings')
        ->set('eraseLookup', '98765 43210')
        ->call('findForErase')
        ->assertSee('2 events on 1 browser(s)')
        ->call('erase')
        ->assertSee('Deleted 2 events, 1 visitors and 1 consent records');

    expect(InsightEvent::pluck('visitor_id')->all())->toBe([$other])
        ->and(InsightVisitor::pluck('id')->all())->toBe([$other])
        ->and(InsightConsent::count())->toBe(0)
        ->and(User::find($customer->id))->not->toBeNull();

    expect(app(InsightsEraser::class)->eraseVisitor($other))->toBe(['events' => 1, 'visitors' => 1, 'consents' => 0]);
});

/*
| Meta Pixel (App\Insights\MetaPixel): off without an ID, and only for visitors who allowed it.
*/

test('the Meta Pixel stays off without an ID and for visitors who did not allow it', function () {
    insightsOn();
    $this->withCookie(VisitorTracker::CONSENT_COOKIE, 'all.1')->withHeader('User-Agent', 'Mozilla/5.0 Chrome/130.0')
        ->get(route('home'))->assertOk()->assertDontSee('data-test="meta-pixel"', false);

    InsightSetting::query()->update(['meta_pixel_id' => '1234567890123456']);
    $this->withCookie(VisitorTracker::CONSENT_COOKIE, 'essential.1')->withHeader('User-Agent', 'Mozilla/5.0 Chrome/130.0')
        ->get(route('home'))->assertOk()->assertDontSee('connect.facebook.net', false);
});

test('with an ID and consent the Pixel loads and sends what the visitor did, with feed product ids', function () {
    insightsOn(['meta_pixel_id' => '1234567890123456']);
    $listing = insightsListing();
    $visitorId = allowOnThisRequest();

    app(CartService::class)->add($listing->id, 2);
    $waiting = session(MetaPixel::SESSION_KEY);
    expect($waiting)->toHaveCount(1)
        ->and($waiting[0]['event'])->toBe('AddToCart')
        ->and($waiting[0]['params']['content_ids'])->toBe([$listing->variant->upid])
        ->and($waiting[0]['params']['value'])->toBe(2398.0)
        ->and($waiting[0]['params']['currency'])->toBe('INR');

    $this->withCookies([VisitorTracker::CONSENT_COOKIE => 'all.1', VisitorTracker::VISITOR_COOKIE => $visitorId])
        ->withHeader('User-Agent', 'Mozilla/5.0 Chrome/130.0')
        ->withSession([MetaPixel::SESSION_KEY => $waiting])
        ->get(route('home'))->assertOk()
        ->assertSee('data-test="meta-pixel"', false)
        ->assertSee("fbq('init', '1234567890123456')", false)
        ->assertSee("fbq('track', 'PageView')", false)
        ->assertSee("fbq('track', 'AddToCart'", false)
        ->assertSee($listing->variant->upid, false);

    // Sent once only
    expect(session(MetaPixel::SESSION_KEY))->toBeNull();
});

test('setting a Pixel ID switches the standard banner to mention Meta and asks everyone again', function () {
    $admin = Admin::factory()->create();
    $admin->givePermissionTo([AdminPermissions::INSIGHTS_VIEW, AdminPermissions::INSIGHTS_MANAGE]);
    insightsOn();

    Livewire::actingAs($admin, 'admin')->test('pages::admin.insights.settings')
        ->set('metaPixelId', 'abc')->call('save')->assertHasErrors('metaPixelId')
        ->set('metaPixelId', '1234567890123456')->call('save')->assertHasNoErrors()
        ->assertSet('bannerText', InsightSetting::DEFAULT_BANNER_ADS);

    $setting = InsightSetting::sole();
    expect($setting->pixelId())->toBe('1234567890123456')
        ->and($setting->banner_version)->toBe(2)
        ->and($setting->banner_text)->toBeNull()
        ->and($setting->bannerText())->toContain('Meta');

    // Own wording that promises nothing goes to advertisers is refused while the Pixel is on
    Livewire::actingAs($admin, 'admin')->test('pages::admin.insights.settings')
        ->set('bannerText', 'We use cookies. Nothing is shared with advertisers, ever, we promise you that.')
        ->call('save')->assertHasErrors('bannerText');

    // Off again: back to the plain wording, asked again
    Livewire::actingAs($admin, 'admin')->test('pages::admin.insights.settings')
        ->set('metaPixelId', '')->call('save')->assertHasNoErrors()
        ->assertSet('bannerText', InsightSetting::DEFAULT_BANNER);
    expect(InsightSetting::sole()->banner_version)->toBe(3);
});
