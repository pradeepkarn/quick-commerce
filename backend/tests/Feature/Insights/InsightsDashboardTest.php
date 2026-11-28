<?php

use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Insights\InsightsReport;
use App\Insights\Models\InsightEvent;
use App\Insights\Models\InsightVisitor;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Orders\Models\Order;
use App\Services\UpidGenerator;
use App\Support\AdminPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| Visitor insights T2 (docs/prompts/visitor-insights.md): the dashboard's numbers, per period in Indian time.
*/

beforeEach(function () {
    Artisan::call('permissions:sync');
    $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'Asia/Kolkata'));
});

function dashboardListing(string $title = 'Wooden Rattle'): Listing
{
    $brand = Brand::create(['name' => 'B'.uniqid(), 'slug' => 'b-'.uniqid(), 'status' => BrandStatus::Approved]);
    $cat = Category::create(['name' => 'Baby Toys', 'slug' => 'baby-toys-'.uniqid()]);
    $vert = Vertical::create(['category_id' => $cat->id, 'name' => 'Rattles', 'slug' => 'rattles-'.uniqid(), 'hsn_code' => '9503', 'gst_rate' => 12]);
    $seller = SellerProfile::factory()->create(['user_id' => User::factory()->create()->id, 'status' => SellerStatus::Approved]);
    $product = Product::create(['vertical_id' => $vert->id, 'brand_id' => $brand->id, 'title' => $title, 'slug' => Str::slug($title).'-'.uniqid(), 'description' => 'x', 'qc_status' => ProductQcStatus::Approved]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'upid' => UpidGenerator::generate(), 'variant_attributes' => [], 'attribute_snapshot' => [], 'qc_status' => VariantQcStatus::Approved]);

    return Listing::create(['seller_profile_id' => $seller->id, 'product_variant_id' => $variant->id, 'sku' => 'S-'.uniqid(), 'mrp' => 50000, 'selling_price' => 40000, 'stock' => 5, 'status' => ListingStatus::Active]);
}

function dashboardVisitor(array $attributes = []): string
{
    $id = (string) Str::ulid();
    InsightVisitor::create(['id' => $id, 'consent_choice' => 'all', 'consent_version' => 1, 'first_seen_at' => now(), 'last_seen_at' => now()] + $attributes);

    return $id;
}

/** @param  array<string, mixed>  $fields */
function dashboardEvent(string $visitorId, string $type, array $fields = []): void
{
    $meta = $fields['meta'] ?? null;
    unset($fields['meta']);
    InsightEvent::insert($fields + ['visitor_id' => $visitorId, 'type' => $type, 'created_at' => now(), 'meta' => $meta !== null ? json_encode($meta) : null]);
}

function insightsViewer(): Admin
{
    $admin = Admin::factory()->create();
    $admin->givePermissionTo(AdminPermissions::INSIGHTS_VIEW);

    return $admin;
}

test('totals, the path to an order and products added but not ordered', function () {
    $rattle = dashboardListing('Wooden Rattle');
    $blocks = dashboardListing('Stacking Blocks');
    $rattleId = $rattle->variant->product_id;
    $blocksId = $blocks->variant->product_id;

    $a = dashboardVisitor(['device' => 'mobile', 'referrer' => 'https://www.google.com/search']);
    $b = dashboardVisitor(['device' => 'desktop', 'utm_source' => 'instagram', 'utm_campaign' => 'diwali']);

    foreach ([$a, $b] as $v) {
        dashboardEvent($v, 'page_view');
        dashboardEvent($v, 'product_view', ['subject_type' => 'product', 'subject_id' => $rattleId]);
        dashboardEvent($v, 'add_to_cart', ['subject_type' => 'listing', 'subject_id' => $rattle->id, 'meta' => ['product_id' => $rattleId, 'qty' => 1]]);
    }
    dashboardEvent($a, 'add_to_cart', ['subject_type' => 'listing', 'subject_id' => $blocks->id, 'meta' => ['product_id' => $blocksId, 'qty' => 1]]);
    dashboardEvent($a, 'checkout_started');
    dashboardEvent($a, 'order_placed', ['meta' => ['order_id' => (string) Str::ulid(), 'listing_ids' => [$rattle->id], 'items' => 1]]);

    // Outside the period: not counted
    dashboardEvent($a, 'page_view', ['created_at' => now()->subDays(20)]);

    $report = new InsightsReport('2026-11-04', '2026-11-10');

    expect($report->totals())->toMatchArray(['visitors' => 2, 'page_views' => 2, 'product_views' => 2, 'add_to_cart' => 3, 'orders' => 1])
        ->and(array_column($report->funnel(), 'visitors'))->toBe([2, 2, 1, 1]);

    $top = $report->topProducts();
    expect($top[0]['product_id'])->toBe($rattleId)
        ->and($top[0])->toMatchArray(['views' => 2, 'visitors' => 2, 'carts' => 2, 'orders' => 1]);

    $carted = collect($report->cartedNotOrdered())->keyBy('product_id');
    expect($carted[$blocksId])->toMatchArray(['carts' => 1, 'orders' => 0])
        ->and($carted[$rattleId])->toMatchArray(['carts' => 2, 'orders' => 1]);

    $audience = $report->audience();
    expect($audience['sources'])->toMatchArray(['Google' => 1, 'instagram' => 1])
        ->and($audience['devices'])->toMatchArray(['mobile' => 1, 'desktop' => 1])
        ->and($audience['campaigns'][0])->toMatchArray(['source' => 'instagram', 'campaign' => 'diwali', 'visitors' => 1]);
});

test('days are counted in Indian time, with empty days shown', function () {
    $v = dashboardVisitor();
    // 9 Nov 20:00 UTC is 10 Nov 01:30 in India
    dashboardEvent($v, 'page_view', ['created_at' => CarbonImmutable::parse('2026-11-09 20:00:00', 'UTC')]);
    dashboardEvent($v, 'page_view', ['created_at' => CarbonImmutable::parse('2026-11-08 10:00:00', 'UTC')]);

    $daily = collect((new InsightsReport('2026-11-08', '2026-11-10'))->daily())->keyBy('date');

    expect($daily->keys()->all())->toBe(['2026-11-08', '2026-11-09', '2026-11-10'])
        ->and($daily['2026-11-08']['page_views'])->toBe(1)
        ->and($daily['2026-11-09']['page_views'])->toBe(0)
        ->and($daily['2026-11-10']['page_views'])->toBe(1);
});

test('searches are grouped in lower case and zero-result ones are listed apart', function () {
    $a = dashboardVisitor();
    $b = dashboardVisitor();
    dashboardEvent($a, 'search', ['search_query' => 'Teddy Bear', 'result_count' => 4]);
    dashboardEvent($b, 'search', ['search_query' => 'teddy bear', 'result_count' => 2]);
    dashboardEvent($b, 'search', ['search_query' => 'rocking horse', 'result_count' => 0]);

    $report = new InsightsReport('2026-11-10', '2026-11-10');

    expect($report->searches()[0])->toBe(['query' => 'teddy bear', 'searches' => 2, 'visitors' => 2, 'avg_results' => 3.0])
        ->and($report->searches(true))->toBe([['query' => 'rocking horse', 'searches' => 1, 'visitors' => 1, 'avg_results' => 0.0]]);
});

test('the dashboard shows each tab to an admin who can view insights', function () {
    $listing = dashboardListing('Musical Crab');
    $v = dashboardVisitor(['user_id' => User::factory()->create(['name' => 'Asha Rao', 'email' => 'asha@example.com'])->id]);
    dashboardEvent($v, 'product_view', ['subject_type' => 'product', 'subject_id' => $listing->variant->product_id]);
    dashboardEvent($v, 'search', ['search_query' => 'rocking horse', 'result_count' => 0]);
    dashboardEvent($v, 'category_view', ['subject_type' => 'vertical', 'subject_id' => $listing->variant->product->vertical_id]);

    $admin = insightsViewer();
    $this->actingAs($admin, 'admin')->get(route('admin.insights.dashboard'))->assertOk()->assertSee('Path to an order')->assertSee('Visitors per day');

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.insights.dashboard');
    $page->set('tab', 'products')->assertSee('Musical Crab')->assertSee('Rattles');
    $page->set('tab', 'searches')->assertSee('rocking horse');
    $page->set('tab', 'visitors')->assertSee('Asha Rao');
    $page->set('search', 'asha@')->assertSee('Asha Rao');
    $page->set('search', 'nobody-here')->assertSee('No visitor matches that.');
    $page->set('tab', 'overview')->set('period', 'custom')->set('from', '2026-10-01')->set('to', '2026-10-05')->assertSee('1 Oct 2026');
});

test('a visitor timeline lists what they did, newest first', function () {
    $listing = dashboardListing('Pull-along Caterpillar');
    $v = dashboardVisitor(['device' => 'tablet']);
    dashboardEvent($v, 'product_view', ['subject_type' => 'product', 'subject_id' => $listing->variant->product_id, 'created_at' => now()->subMinutes(5)]);
    dashboardEvent($v, 'add_to_cart', ['subject_type' => 'listing', 'subject_id' => $listing->id, 'meta' => ['product_id' => $listing->variant->product_id, 'qty' => 2]]);

    $this->actingAs(insightsViewer(), 'admin')
        ->get(route('admin.insights.visitor', $v))
        ->assertOk()
        ->assertSee('Anonymous visitor')
        ->assertSeeInOrder(['Added to cart', 'Pull-along Caterpillar × 2', 'Viewed a product', 'Pull-along Caterpillar']);

    $this->actingAs(insightsViewer(), 'admin')->get(route('admin.insights.visitor', (string) Str::ulid()))->assertNotFound();
});

test('admins without the view permission cannot open the dashboard or a timeline', function () {
    $v = dashboardVisitor();
    $admin = Admin::factory()->create();

    $this->actingAs($admin, 'admin')->get(route('admin.insights.dashboard'))->assertForbidden();
    $this->actingAs($admin, 'admin')->get(route('admin.insights.visitor', $v))->assertForbidden();
});

test('orders count every customer from the orders themselves, cancelled shown apart, unpaid online and hidden left out', function () {
    $user = User::factory()->create();
    $order = fn (array $a) => Order::forceCreate(array_merge([
        'order_number' => 'KH-T-'.Str::upper(Str::random(6)),
        'user_id' => $user->id,
        'checkout_intent_id' => (string) Str::ulid(),
        'source' => 'cart',
        'status' => 'placed',
        'delivery_address' => ['name' => 'A'],
        'delivery_state' => 'KA',
        'payment_method' => 'cash_on_delivery',
        'payment_status' => 'pending',
        'items_mrp_total' => 10000,
        'discount_total' => 0,
        'coupon_discount_total' => 0,
        'delivery_fee' => 0,
        'grand_total' => 10000,
        'placed_at' => now(),
    ], $a));

    $order([]); // cash on delivery, nobody tracked
    $order(['payment_method' => 'online', 'payment_status' => 'completed', 'status' => 'cancelled']); // paid, then cancelled
    $order(['payment_method' => 'online', 'payment_status' => 'cancelled', 'status' => 'cancelled']); // never paid
    $order(['admin_state' => 'test']); // hidden by admin

    $report = new InsightsReport(now('Asia/Kolkata')->toDateString(), now('Asia/Kolkata')->toDateString());
    expect($report->shopOrders())->toBe(['placed' => 2, 'cancelled' => 1])
        ->and($report->totals()['orders'])->toBe(0); // nobody allowed tracking

    $this->actingAs(insightsViewer(), 'admin')->get(route('admin.insights.dashboard'))->assertOk()
        ->assertSeeHtml('data-test="insights-shop-orders"')
        ->assertSee('Orders (all customers)')
        ->assertSee('1 cancelled')
        ->assertSee('count only visitors who chose');
});
