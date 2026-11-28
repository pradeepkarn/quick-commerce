<?php

use App\Content\Enums\LinkType;
use App\Content\Enums\PageStatus;
use App\Content\Enums\PageType;
use App\Content\Enums\SectionVisibility;
use App\Content\Models\ContentPage;
use App\Content\Models\ContentSection;
use App\Content\Models\ContentSectionItem;
use App\Content\Services\PagePublishService;
use App\Enums\ProductQcStatus;
use App\Models\Category;
use App\Models\SellerProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// These tests cover the general home page; the lamp-focused one has its own (HomeLampsTest)
beforeEach(fn () => config(['catalog.home_focus' => false]));

/**
 * Every href, src and srcset on the page that points at a host other than the one serving it.
 *
 * @return list<string>
 */
function offSiteLinks(string $html): array
{
    preg_match_all('#(?:href|src|srcset)="(https?://[^"\s]+)#', $html, $matches);
    $host = parse_url(url('/'), PHP_URL_HOST);

    return array_values(array_filter($matches[1], fn ($url) => parse_url($url, PHP_URL_HOST) !== $host));
}

test('the home page is built from live store data', function () {
    $bigDeal = makeSearchableProduct(['title' => 'Wooden Puzzle Big Deal', 'mrp' => 100000, 'selling_price' => 50000]);
    $smallDeal = makeSearchableProduct(['title' => 'Rubber Duck Small Deal', 'mrp' => 100000, 'selling_price' => 90000]);
    $fullPrice = makeSearchableProduct(['title' => 'Kite Full Price', 'mrp' => 80000, 'selling_price' => 80000]);
    $soldOut = makeSearchableProduct(['title' => 'Yo-yo Sold Out', 'mrp' => 100000, 'selling_price' => 10000, 'stock' => 0]);
    $hidden = makeSearchableProduct(['title' => 'Spinning Top Hidden']);
    $hidden->update(['qc_status' => ProductQcStatus::Rejected]);

    $html = $this->get(route('home'))->assertOk()->getContent();

    // Deals: biggest discount first; sold-out items and products the catalog does not list never appear
    expect($html)->toContain('Today&#039;s best deals')
        ->and(strpos($html, 'Wooden Puzzle Big Deal'))->toBeLessThan(strpos($html, 'Rubber Duck Small Deal'))
        ->and($html)->not->toContain('Yo-yo Sold Out')
        ->and($html)->not->toContain('Spinning Top Hidden')
        // New arrivals: the in-stock product that is not a deal
        ->and($html)->toContain('New arrivals')
        ->and($html)->toContain('Kite Full Price');

    // Shop by category: the real category with its listed product count (the sold-out one is still listed)
    expect($html)->toContain('Shop by category')
        ->and($html)->toContain('href="/products?category=electronics"')
        ->and($html)->toContain('4 products');
});

test('seller cards say where the seller ships from', function () {
    makeSearchableProduct();
    $seller = SellerProfile::query()->firstOrFail();
    $seller->update(['store_name' => 'Jaipur Toy House', 'pickup_city' => 'Jaipur', 'pickup_state' => 'Rajasthan']);

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('Meet our sellers')
        ->assertSee('Jaipur Toy House')
        ->assertSee('Ships from Jaipur, Rajasthan')
        ->assertSee('href="/sellers/'.$seller->store_slug.'"', false);
});

test('the promises strip states the configured returns window and cash on delivery limit', function () {
    config(['returns.default_return_window_days' => 10, 'shipping.cod_max_limit_inr' => 25000]);

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('Cash on delivery')
        ->assertSee('₹25,000')
        ->assertSee('10-day returns');
});

test('without products the live sections stay hidden and the page still renders', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertSee('Shop from verified sellers across India')
        ->assertDontSee('id="home-deals"', false)
        ->assertDontSee('id="home-categories"', false);
});

test('a published CMS home page keeps its hero above the live sections, with every link on this site', function () {
    makeSearchableProduct(['title' => 'Cricket Bat Deal', 'mrp' => 200000, 'selling_price' => 150000]);
    $category = Category::query()->where('slug', 'electronics')->firstOrFail();

    $page = ContentPage::create(['title' => 'Home', 'slug' => 'home', 'type' => PageType::Home, 'status' => PageStatus::Draft]);
    $section = ContentSection::create([
        'page_id' => $page->id,
        'type' => 'category_nav',
        'schema_version' => 1,
        'position' => 1,
        'visibility' => SectionVisibility::All,
        'settings' => [],
    ]);
    foreach ([[LinkType::Category, (string) $category->id, null], [LinkType::Search, null, 'cricket']] as $i => [$type, $id, $url]) {
        ContentSectionItem::create([
            'section_id' => $section->id,
            'position' => $i + 1,
            'link_type' => $type,
            'link_id' => $id,
            'link_url' => $url,
            'settings' => [],
        ]);
    }
    app(PagePublishService::class)->publish($page);

    $html = $this->get(route('home'))->assertOk()->getContent();

    expect(strpos($html, 'data-section-type="category_nav"'))->toBeLessThan(strpos($html, 'Today&#039;s best deals'))
        // A tile without a custom label shows the category's own name, and links stay relative
        ->and($html)->toContain('href="/products?category=electronics"')
        ->and($html)->toContain('href="/products?q=cricket"')
        ->and($html)->toContain('Electronics')
        ->and(offSiteLinks($html))->toBe([]);
});
