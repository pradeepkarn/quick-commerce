<?php

use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Insights\InterestProfile;
use App\Insights\Models\InsightEvent;
use App\Insights\Models\InsightSegment;
use App\Insights\Models\InsightSetting;
use App\Insights\Models\InsightVisitor;
use App\Insights\Recommender;
use App\Insights\SegmentQuery;
use App\Insights\VisitorTracker;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Services\UpidGenerator;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| Visitor insights T3 (docs/prompts/visitor-insights.md): interest profiles, recommendation rows and segments.
*/

beforeEach(function () {
    Cache::flush();
    $this->seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved]);
    $this->brand = Brand::create(['name' => 'ToyCo', 'slug' => 'toyco-'.uniqid(), 'status' => BrandStatus::Approved]);
    $this->category = Category::create(['name' => 'Baby', 'slug' => 'baby-'.uniqid()]);
    $this->rattles = Vertical::create(['category_id' => $this->category->id, 'name' => 'Rattles', 'slug' => 'rattles-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 12]);
    $this->lamps = Vertical::create(['category_id' => Category::create(['name' => 'Home', 'slug' => 'home-'.uniqid()])->id, 'name' => 'Lamps', 'slug' => 'lamps-'.uniqid(), 'hsn_code' => '9405', 'gst_rate' => 18]);
});

/** A product on sale (buy-box listing set, in stock), with its listing. */
function recProduct(Vertical $vertical, string $title, int $price = 40000, bool $inStock = true): Product
{
    $product = Product::create([
        'vertical_id' => $vertical->id, 'brand_id' => test()->brand->id, 'title' => $title, 'slug' => Str::slug($title).'-'.uniqid(),
        'description' => 'x', 'qc_status' => ProductQcStatus::Approved,
    ]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'attribute_snapshot' => [], 'qc_status' => VariantQcStatus::Approved]);
    $listing = Listing::create([
        'seller_profile_id' => test()->seller->id, 'product_variant_id' => $variant->id, 'sku' => 'S-'.uniqid(),
        'mrp' => $price + 10000, 'selling_price' => $price, 'stock' => $inStock ? 5 : 0, 'status' => ListingStatus::Active,
    ]);
    $product->forceFill(['buy_box_listing_id' => $listing->id, 'min_price' => $price, 'in_stock' => $inStock])->save();

    return $product->fresh();
}

function recVisitor(?int $userId = null): string
{
    $id = (string) Str::ulid();
    InsightVisitor::create(['id' => $id, 'user_id' => $userId, 'consent_choice' => 'all', 'consent_version' => 1, 'first_seen_at' => now(), 'last_seen_at' => now()]);

    return $id;
}

function recView(string $visitorId, Product $product, ?int $userId = null, int $daysAgo = 0): void
{
    InsightEvent::insert(['visitor_id' => $visitorId, 'user_id' => $userId, 'type' => 'product_view', 'subject_type' => 'product', 'subject_id' => $product->id, 'created_at' => now()->subDays($daysAgo)]);
}

test('the interest profile favours recent activity and spans a customer’s browsers', function () {
    $rattle = recProduct($this->rattles, 'Wooden Rattle', 30000);
    $lamp = recProduct($this->lamps, 'Star Lamp', 90000);
    $customer = User::factory()->create();
    $phone = recVisitor($customer->id);
    $laptop = recVisitor($customer->id);

    // Two lamp views long ago, one rattle view today: the rattle type wins
    recView($phone, $lamp, $customer->id, 60);
    recView($phone, $lamp, $customer->id, 60);
    recView($laptop, $rattle, $customer->id);

    $profile = InterestProfile::build(null, $customer->id);

    expect(array_key_first($profile->verticals))->toBe($this->rattles->id)
        ->and($profile->viewed)->toBe([$rattle->id, $lamp->id])
        ->and($profile->priceLow)->toBe(30000);
});

test('picked for you suggests new products of the liked type near their price, and recently viewed skips ordered ones', function () {
    $seen = recProduct($this->rattles, 'Seen Rattle', 30000);
    $cheapNew = recProduct($this->rattles, 'Similar Rattle', 32000);
    $pricey = recProduct($this->rattles, 'Silver Rattle', 300000);
    recProduct($this->lamps, 'Some Lamp', 30000);
    recProduct($this->rattles, 'Sold Out Rattle', 30000, inStock: false);

    $v = recVisitor();
    recView($v, $seen);
    recView($v, $seen);

    $profile = InterestProfile::build($v, null);
    $picked = app(Recommender::class)->pickedForYou($profile);

    expect($picked->pluck('title')->all())->toBe(['Similar Rattle', 'Silver Rattle'])
        ->and(app(Recommender::class)->recentlyViewed($profile)->pluck('id')->all())->toBe([$seen->id]);

    $ordered = new InterestProfile(viewed: [$seen->id], ordered: [$seen->id]);
    expect(app(Recommender::class)->recentlyViewed($ordered))->toHaveCount(0);
});

test('customers also viewed uses shared views, then fills with the same type at a similar price', function () {
    $a = recProduct($this->rattles, 'Rattle A', 30000);
    $lamp = recProduct($this->lamps, 'Lamp B', 50000);
    $near = recProduct($this->rattles, 'Rattle Near', 31000);
    $far = recProduct($this->rattles, 'Rattle Far', 500000);

    foreach (range(1, 3) as $i) {
        $v = recVisitor();
        recView($v, $a);
        recView($v, $lamp);
    }

    $titles = app(Recommender::class)->alsoViewed([$a->id])->pluck('title')->all();

    expect($titles)->toBe(['Lamp B', 'Rattle Near', 'Rattle Far'])->not->toContain('Rattle A');
});

test('the home row shows personal rows only with consent; popular is shown to everyone', function () {
    InsightSetting::query()->create(['tracking_enabled' => true, 'banner_version' => 1]);
    $seen = recProduct($this->rattles, 'Seen Rattle', 30000);
    recProduct($this->rattles, 'Other Rattle', 30000);
    $v = recVisitor();
    recView($v, $seen);

    // Too little data to call anything popular: no row (and no repeat of "New arrivals")
    Livewire::test('recommendations', ['spot' => 'home'])->assertDontSee('Popular right now');

    // Four products viewed by others in the last two weeks
    foreach (['Lamp One', 'Lamp Two', 'Lamp Three'] as $title) {
        recView(recVisitor(), recProduct($this->lamps, $title, 50000));
    }
    Cache::forget('insights.popular');

    // No consent cookie: only "Popular right now"
    Livewire::test('recommendations', ['spot' => 'home'])
        ->assertSee('Popular right now')->assertSee('Lamp Two')->assertDontSee('Recently viewed')->assertDontSee('Picked for you');

    Livewire::withCookies([VisitorTracker::CONSENT_COOKIE => 'all.1', VisitorTracker::VISITOR_COOKIE => $v])
        ->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/130.0'])
        ->test('recommendations', ['spot' => 'home'])
        ->assertSee('Recently viewed')->assertSee('Seen Rattle')->assertSee('Picked for you')->assertSee('Other Rattle');

    InsightSetting::query()->update(['recommendations_enabled' => false]);
    Cache::forget(InsightSetting::CACHE_KEY);
    Livewire::test('recommendations', ['spot' => 'home'])->assertDontSee('Popular right now');
});

test('product pages and the cart load the recommendations row lazily', function () {
    $product = recProduct($this->rattles, 'Page Rattle', 30000);

    $this->get(route('product.show', ['slug' => $product->slug, 'upid' => $product->variants->first()->upid]))
        ->assertOk()
        ->assertSee('recommendations', false);

    Livewire::test('recommendations', ['spot' => 'product', 'productIds' => [$product->id]])->assertOk();
});

test('segments match by event, type and no order, and export a CSV', function () {
    Artisan::call('permissions:sync');
    $rattle = recProduct($this->rattles, 'Wooden Rattle', 30000);
    $lamp = recProduct($this->lamps, 'Star Lamp', 90000);
    $customer = User::factory()->create(['name' => 'Asha Rao', 'email' => 'asha@example.com']);
    $buyer = User::factory()->create(['name' => 'Bina']);

    $asha = recVisitor($customer->id);
    $bina = recVisitor($buyer->id);
    $anon = recVisitor();
    foreach ([$asha, $bina] as $v) {
        recView($v, $rattle);
        recView($v, $rattle);
        recView($v, $rattle);
    }
    recView($anon, $lamp);
    InsightEvent::insert(['visitor_id' => $bina, 'user_id' => $buyer->id, 'type' => 'order_placed', 'created_at' => now(), 'meta' => json_encode(['listing_ids' => []])]);
    InsightEvent::insert(['visitor_id' => $anon, 'type' => 'search', 'search_query' => 'rocking horse', 'result_count' => 0, 'created_at' => now()]);

    $query = app(SegmentQuery::class);
    $rattles3NoOrder = ['days' => 30, 'conditions' => [['event' => 'product_view', 'scope' => 'vertical', 'scope_id' => $this->rattles->id, 'min' => 3]], 'no_order' => true];

    expect($query->visitors($rattles3NoOrder)->pluck('id')->all())->toBe([$asha])
        ->and($query->visitors(['days' => 30, 'conditions' => [['event' => 'product_view', 'scope' => 'category', 'scope_id' => $this->category->id, 'min' => 3]]])->count())->toBe(2)
        ->and($query->visitors(['days' => 30, 'conditions' => [['event' => 'search_zero', 'scope' => 'any', 'min' => 1]]])->pluck('id')->all())->toBe([$anon])
        ->and($query->count(['days' => 30, 'conditions' => [['event' => 'product_view', 'scope' => 'any', 'min' => 1]], 'customers_only' => true]))->toBe(['visitors' => 2, 'customers' => 2]);

    $segment = InsightSegment::create(['name' => 'Rattle fans, no order', 'rules' => SegmentQuery::normalise($rattles3NoOrder)]);
    $admin = Admin::factory()->create();
    $admin->givePermissionTo([AdminPermissions::INSIGHTS_VIEW, AdminPermissions::INSIGHTS_MANAGE]);

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.insights.segments')
        ->assertSee('Rattle fans, no order')
        ->assertSee('Viewed a product of type Rattles 3+ times in the last 30 days, no order')
        ->call('select', $segment->id)
        ->assertSee('Asha Rao');

    $page->call('export')->assertFileDownloaded();

    expect(AdminActivityLog::where('action', 'insights.segment_exported')->count())->toBe(1);
});

test('admin can add the example segments and build one; viewers cannot change or export', function () {
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create();
    $admin->givePermissionTo([AdminPermissions::INSIGHTS_VIEW, AdminPermissions::INSIGHTS_MANAGE]);

    Livewire::actingAs($admin, 'admin')->test('pages::admin.insights.segments')
        ->call('addExamples')
        ->assertSee('Left something in the cart (7 days)')
        ->call('newSegment')
        ->set('name', 'Lamp lovers')
        ->set('conditions.0.event', 'category_view')
        ->set('conditions.0.scope', 'vertical')
        ->set('conditions.0.scope_id', (string) $this->lamps->id)
        ->set('conditions.0.min', '2')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Lamp lovers');

    expect(InsightSegment::count())->toBe(4)
        ->and(InsightSegment::where('name', 'Lamp lovers')->first()->rules['conditions'][0])->toMatchArray(['event' => 'category_view', 'scope' => 'vertical', 'scope_id' => $this->lamps->id, 'min' => 2]);

    $viewer = Admin::factory()->create();
    $viewer->givePermissionTo(AdminPermissions::INSIGHTS_VIEW);
    $segment = InsightSegment::first();
    Livewire::actingAs($viewer, 'admin')->test('pages::admin.insights.segments')
        ->assertDontSee('New segment')
        ->call('select', $segment->id)->call('export')->assertForbidden();
});

test('CSV cells cannot run as spreadsheet formulas', function () {
    expect(SegmentQuery::csvSafe('=HYPERLINK("x")'))->toBe('\'=HYPERLINK("x")')
        ->and(SegmentQuery::csvSafe('Asha'))->toBe('Asha')
        ->and(SegmentQuery::csvSafe(null))->toBe('');
});

test('the customer dashboard shows what they viewed, or the newest products when there is nothing to show', function () {
    InsightSetting::query()->create(['tracking_enabled' => true, 'banner_version' => 1]);
    $older = recProduct($this->rattles, 'Older Rattle', 30000);
    $seen = recProduct($this->rattles, 'Seen Rattle', 30000);
    $newest = recProduct($this->lamps, 'Newest Lamp', 50000);
    $customer = User::factory()->create();
    $v = recVisitor($customer->id);
    recView($v, $seen, $customer->id);

    // Allowed personalisation: their own recently viewed products
    Livewire::actingAs($customer)->withCookies([VisitorTracker::CONSENT_COOKIE => 'all.1', VisitorTracker::VISITOR_COOKIE => $v])
        ->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/130.0'])
        ->test('recommendations', ['spot' => 'dashboard'])
        ->assertSee('Recently viewed')->assertSee('Seen Rattle')->assertDontSee('Newest Lamp');

    // No consent on this browser (a fresh request, as each page load is): what is new, newest first
    app()->forgetScopedInstances();
    Livewire::actingAs($customer)->withCookies([VisitorTracker::CONSENT_COOKIE => 'essential.1', VisitorTracker::VISITOR_COOKIE => $v])
        ->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/130.0'])
        ->test('recommendations', ['spot' => 'dashboard'])
        ->assertDontSee('Recently viewed')->assertSee('New arrivals')
        ->assertSeeInOrder(['Newest Lamp', 'Seen Rattle', 'Older Rattle']);

    $this->actingAs($customer)->get(route('dashboard'))->assertOk()->assertSee('recommendations', false);
});

test('the dashboard row still works on the next page load, when the profile comes from a database cache', function () {
    // The live site caches in the database: an object cached there came back as __PHP_Incomplete_Class (500 error)
    config(['cache.default' => 'database']);
    Cache::flush();
    InsightSetting::query()->create(['tracking_enabled' => true, 'banner_version' => 1]);
    $seen = recProduct($this->rattles, 'Seen Rattle', 30000);
    $customer = User::factory()->create();
    $v = recVisitor($customer->id);
    recView($v, $seen, $customer->id);

    foreach ([1, 2] as $load) {
        app()->forgetScopedInstances();
        Livewire::actingAs($customer)->withCookies([VisitorTracker::CONSENT_COOKIE => 'all.1', VisitorTracker::VISITOR_COOKIE => $v])
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/130.0'])
            ->test('recommendations', ['spot' => 'dashboard'])
            ->assertOk()
            ->assertSee('Recently viewed')->assertSee('Seen Rattle');
    }

    $cached = Cache::get('insights.profile.v2.u'.$customer->id);
    expect($cached)->toBeArray()
        ->and(InterestProfile::fromArray($cached)->viewed)->toBe([$seen->id]);
});
