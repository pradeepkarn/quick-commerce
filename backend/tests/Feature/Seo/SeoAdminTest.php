<?php

use App\Content\Enums\PageStatus;
use App\Content\Enums\PageType;
use App\Content\Models\ContentMedia;
use App\Content\Models\ContentPage;
use App\Content\Services\MediaUploadService;
use App\Content\Services\PagePublishService;
use App\Http\Controllers\SitemapController;
use App\Models\Admin;
use App\Models\Category;
use App\Models\Product;
use App\Models\Vertical;
use App\SEO\Enums\SeoSubjectType;
use App\SEO\Models\SeoOverride;
use App\SEO\Services\SeoOverrideService;
use App\SEO\Services\SeoSettingsService;
use App\SEO\Support\TitlePattern;
use App\Services\ProductBuyBoxService;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Artisan::call('permissions:sync');
    Storage::fake('public');
    config(['seo.indexing' => true]);
    SitemapController::clearCache();
});

function seoProduct(): Product
{
    $product = makeSearchableProduct(['title' => 'Moon Lamp', 'brand' => 'Glowco', 'category' => 'Lamps', 'vertical' => 'Night Lamps']);
    app(ProductBuyBoxService::class)->refresh($product);

    return $product->fresh(['variants', 'brand']);
}

function productUrl(Product $product): string
{
    return route('product.show', ['slug' => $product->slug, 'upid' => $product->variants->first()->upid]);
}

function seoAdmin(string ...$permissions): Admin
{
    $admin = Admin::factory()->create();
    $admin->givePermissionTo($permissions);

    return $admin;
}

test('without overrides every page prints its automatic title and description', function () {
    $product = seoProduct();

    $this->get(productUrl($product))
        ->assertOk()
        ->assertSee('<title>Glowco Moon Lamp - ', false)
        ->assertSee('<meta name="robots" content="index, follow, max-image-preview:large">', false);

    $this->get(route('products.index', ['category' => 'lamps']))
        ->assertSee('<meta name="description" content="Shop Lamps online. Browse verified deals, wide selections, and fast delivery.">', false);

    $this->get(route('grievance-officer'))->assertSee('<title>Grievance Officer - ', false);
});

test('an admin title and description replace the automatic ones on each kind of page', function () {
    $product = seoProduct();
    $service = app(SeoOverrideService::class);
    $category = Category::where('slug', 'lamps')->sole();
    $vertical = Vertical::where('slug', 'night-lamps')->sole();
    $seller = $product->buyBoxListing->sellerProfile;

    $service->save(SeoSubjectType::Product, $product->id, 'Moon lamp for kids', 'A soft night light.', false);
    $service->save(SeoSubjectType::Category, $category->id, 'Lamps for every room', null, false);
    $service->save(SeoSubjectType::Vertical, $vertical->id, null, 'Night lamps that glow.', false);
    $service->save(SeoSubjectType::Seller, $seller->id, 'Official store', null, false);
    $service->save(SeoSubjectType::Route, 'products.index', 'Shop everything', null, false);

    $this->get(productUrl($product))
        ->assertSee('<title>Moon lamp for kids - ', false)
        ->assertSee('<meta name="description" content="A soft night light.">', false)
        ->assertSee('<meta property="og:type" content="product">', false)
        ->assertSee('application/ld+json', false);

    $this->get(route('products.index', ['category' => 'lamps']))
        ->assertSee('<title>Lamps for every room - ', false)
        // An empty field keeps the automatic text
        ->assertSee('Shop Lamps online.', false);

    $this->get(route('products.index', ['vertical' => 'night-lamps']))
        ->assertSee('<title>Night Lamps - ', false)
        ->assertSee('<meta name="description" content="Night lamps that glow.">', false);

    $this->get(route('sellers.show', ['slug' => $seller->store_slug]))->assertSee('<title>Official store - ', false);
    $this->get(route('products.index'))->assertSee('<title>Shop everything - ', false);
});

test('hiding a page sets noindex and drops it from the sitemap', function () {
    $product = seoProduct();
    $category = Category::where('slug', 'lamps')->sole();
    $seller = $product->buyBoxListing->sellerProfile;
    $service = app(SeoOverrideService::class);

    $this->get(route('sitemap.categories'))->assertSee(route('products.index', ['category' => 'lamps']), false);
    $this->get(route('sitemap.products', ['chunk' => 1]))->assertSee(productUrl($product), false);

    $service->save(SeoSubjectType::Product, $product->id, null, null, true);
    $service->save(SeoSubjectType::Category, $category->id, null, null, true);
    $service->save(SeoSubjectType::Seller, $seller->id, null, null, true);
    $service->save(SeoSubjectType::Route, 'grievance-officer', null, null, true);

    $this->get(productUrl($product))->assertSee('<meta name="robots" content="noindex, follow">', false);
    $this->get(route('grievance-officer'))->assertSee('<meta name="robots" content="noindex, follow">', false);

    // Saving cleared the cached sitemap sections
    $this->get(route('sitemap.categories'))->assertDontSee(route('products.index', ['category' => 'lamps']), false);
    $this->get(route('sitemap.products', ['chunk' => 1]))->assertDontSee(productUrl($product), false);
    $this->get(route('sitemap.sellers'))->assertDontSee(route('sellers.show', ['slug' => $seller->store_slug]), false);
    $this->get(route('sitemap.pages'))->assertDontSee(route('grievance-officer'), false);
});

test('an override cannot make a page indexable that the code keeps out of search engines', function () {
    seoProduct();
    app(SeoOverrideService::class)->save(SeoSubjectType::Route, 'products.index', 'Shop everything', null, false);

    $this->get(route('products.index', ['sort' => 'price_asc']))
        ->assertSee('<meta name="robots" content="noindex, follow">', false);
});

test('saved text is plain and an empty override is removed', function () {
    $product = seoProduct();
    $service = app(SeoOverrideService::class);

    $service->save(SeoSubjectType::Product, $product->id, '<b>Moon</b>   lamp', "<script>alert(1)</script>Glows\nsoftly", false);
    $override = SeoOverride::sole();
    expect($override->title)->toBe('Moon lamp')
        ->and($override->description)->toBe('alert(1)Glows softly');

    $service->save(SeoSubjectType::Product, $product->id, '  ', '', false);
    expect(SeoOverride::count())->toBe(0);
});

test('verification codes accept a pasted meta tag, reject anything else, and show only on the home page', function () {
    $settings = app(SeoSettingsService::class);

    $settings->saveVerification('<meta name="google-site-verification" content="abc_DEF-123" />', 'B1NG', null);

    expect($settings->get())->toMatchArray(['google_verification' => 'abc_DEF-123', 'bing_verification' => 'B1NG'])
        ->and(fn () => $settings->parseVerificationCode('abc" onload="x'))->toThrow(InvalidArgumentException::class);

    $this->get(route('home'))
        ->assertSee('<meta name="google-site-verification" content="abc_DEF-123">', false)
        ->assertSee('<meta name="msvalidate.01" content="B1NG">', false);

    $this->get(route('grievance-officer'))->assertDontSee('google-site-verification', false);
});

test('the SEO editor saves, previews and resets a page', function () {
    $product = seoProduct();
    $admin = seoAdmin(AdminPermissions::SEO_MANAGE);

    Livewire::actingAs($admin, 'admin')
        ->test('admin.seo-editor')
        ->dispatch('open-seo-editor', type: 'product', key: $product->id)
        ->assertSet('open', true)
        ->assertSee('Glowco Moon Lamp')
        ->set('title', 'Moon lamp for kids')
        ->assertSee('Moon lamp for kids - ')
        ->set('noindex', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('open', false)
        ->assertDispatched('seo-saved');

    $override = SeoOverride::sole();
    expect($override->title)->toBe('Moon lamp for kids')
        ->and($override->noindex)->toBeTrue()
        ->and($override->updated_by)->toBe($admin->id);

    Livewire::actingAs($admin, 'admin')
        ->test('admin.seo-editor')
        ->dispatch('open-seo-editor', type: 'product', key: $product->id)
        ->assertSet('title', 'Moon lamp for kids')
        ->call('resetToAutomatic');

    expect(SeoOverride::count())->toBe(0);
});

test('the SEO editor refuses staff without seo.manage and pages that do not exist', function () {
    $product = seoProduct();

    Livewire::actingAs(seoAdmin(AdminPermissions::SEO_VIEW), 'admin')
        ->test('admin.seo-editor')
        ->dispatch('open-seo-editor', type: 'product', key: $product->id)
        ->assertForbidden();

    $manager = seoAdmin(AdminPermissions::SEO_MANAGE);

    Livewire::actingAs($manager, 'admin')
        ->test('admin.seo-editor')
        ->dispatch('open-seo-editor', type: 'route', key: 'cart.index')
        ->assertNotFound();

    // A tampered subject is checked again on save
    Livewire::actingAs($manager, 'admin')
        ->test('admin.seo-editor')
        ->set('subjectType', 'product')
        ->set('subjectKey', '999999')
        ->call('save')
        ->assertNotFound();

    expect(SeoOverride::count())->toBe(0);
});

test('view-only staff can open the SEO page but not change verification codes', function () {
    $viewer = seoAdmin(AdminPermissions::SEO_VIEW);

    $this->actingAs($viewer, 'admin')->get(route('admin.seo.settings'))
        ->assertOk()
        ->assertSee('Search engine verification')
        ->assertDontSee('Save codes');

    Livewire::actingAs($viewer, 'admin')
        ->test('pages::admin.seo.settings')
        ->set('googleVerification', 'abc')
        ->call('saveVerification')
        ->assertForbidden();

    Livewire::actingAs(seoAdmin(AdminPermissions::SEO_VIEW, AdminPermissions::SEO_MANAGE), 'admin')
        ->test('pages::admin.seo.settings')
        ->set('googleVerification', 'bad code!')
        ->call('saveVerification')
        ->assertHasErrors('googleVerification')
        ->set('googleVerification', '<meta name="google-site-verification" content="good-code" />')
        ->call('saveVerification')
        ->assertHasNoErrors()
        ->assertSet('googleVerification', 'good-code');
});

test('SEO buttons show only to staff with seo.manage', function () {
    seoProduct();

    $this->actingAs(seoAdmin(AdminPermissions::CATALOG_CATEGORIES), 'admin')
        ->get(route('admin.catalog.categories'))
        ->assertOk()
        ->assertDontSee('data-test="seo-button"', false);

    $this->actingAs(seoAdmin(AdminPermissions::CATALOG_CATEGORIES, AdminPermissions::SEO_MANAGE), 'admin')
        ->get(route('admin.catalog.categories'))
        ->assertSee('data-test="seo-button"', false);
});

test('a CMS page\'s SEO is edited in the builder and goes live when the page is published', function () {
    $page = ContentPage::create(['title' => 'About Us', 'slug' => 'about-us', 'type' => PageType::Static, 'status' => PageStatus::Draft]);
    app(PagePublishService::class)->publish($page);
    $admin = seoAdmin(AdminPermissions::PAGES_VIEW, AdminPermissions::PAGES_MANAGE, AdminPermissions::PAGES_PUBLISH);

    $builder = Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.content.page-builder', ['page' => $page->id])
        ->call('openSeoModal')
        ->assertSee('About Us - ')
        ->set('seoTitle', '<b>Who we are</b>')
        ->set('seoDescription', 'A family business since 1998.')
        ->assertSee('Who we are - ')
        ->call('saveSeo')
        ->assertHasNoErrors()
        ->assertSet('showSeoModal', false);

    expect($page->fresh()->seo_title)->toBe('Who we are');
    expect($builder->instance()->seoChangedSincePublish)->toBeTrue();

    // The live site shows the published version until the page is published again
    $this->get(route('content.page', ['slug' => 'about-us']))->assertSee('<title>About Us - ', false);

    $builder->call('publishNow');

    $this->get(route('content.page', ['slug' => 'about-us']))
        ->assertSee('<title>Who we are - ', false)
        ->assertSee('<meta name="description" content="A family business since 1998.">', false);
});

test('staff who can only view pages cannot change a page\'s SEO', function () {
    $page = ContentPage::create(['title' => 'About Us', 'slug' => 'about-us', 'type' => PageType::Static, 'status' => PageStatus::Draft]);

    Livewire::actingAs(seoAdmin(AdminPermissions::PAGES_VIEW), 'admin')
        ->test('pages::admin.content.page-builder', ['page' => $page->id])
        ->set('seoTitle', 'Hijacked')
        ->call('saveSeo')
        ->assertForbidden();

    expect($page->fresh()->seo_title)->toBeNull();
});

/**
 * A real PNG in the content media library.
 */
function seoMedia(int $width = 1200, int $height = 630): ContentMedia
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagepng($image);
    $bytes = (string) ob_get_clean();
    imagedestroy($image);

    Storage::disk('public')->put("content-media/share-{$width}.png", $bytes);

    return ContentMedia::create([
        'filename' => "share-{$width}.png", 'disk' => 'public', 'path' => "content-media/share-{$width}.png",
        'mime_type' => 'image/png', 'size_bytes' => strlen($bytes), 'width' => $width, 'height' => $height, 'alt_text' => 'Share',
    ]);
}

test('patterns fill the automatic text of every page without its own SEO', function () {
    $product = seoProduct();
    $settings = app(SeoSettingsService::class);
    $settings->savePatterns(
        ['product' => '{title} by {brand} | {category}', 'category' => 'Buy {name} online'],
        ['product' => 'Order {title} on {site} with cash on delivery.'],
    );

    $this->get(productUrl($product))
        ->assertSee('<title>Moon Lamp by Glowco | Lamps - ', false)
        ->assertSee('<meta name="description" content="Order Moon Lamp on '.brand_name().' with cash on delivery.">', false);

    $this->get(route('products.index', ['category' => 'lamps']))->assertSee('<title>Buy Lamps online - ', false);

    // A page's own SEO still wins over the pattern
    app(SeoOverrideService::class)->save(SeoSubjectType::Product, $product->id, 'Hand-written title', null, false);
    $this->get(productUrl($product))->assertSee('<title>Hand-written title - ', false);
});

test('patterns reject placeholders their page kind does not have, and empty values leave no dangling dash', function () {
    $settings = app(SeoSettingsService::class);

    expect(fn () => $settings->savePatterns(['category' => '{name} {price}'], []))
        ->toThrow(InvalidArgumentException::class, '{price} is not available here');

    expect(TitlePattern::fill('{title} - {brand}', ['title' => 'Lamp', 'brand' => null]))->toBe('Lamp')
        ->and(TitlePattern::fill('{brand}', ['brand' => '']))->toBeNull();
});

test('a page\'s share image and the default share image reach og:image', function () {
    $product = seoProduct();
    $pageImage = seoMedia(1200);
    $defaultImage = seoMedia(1600);

    app(SeoSettingsService::class)->saveDefaults(null, $defaultImage->id);

    // Grievance officer has no image of its own: the default share image, as a large card
    $this->get(route('grievance-officer'))
        ->assertSee('<meta property="og:image" content="'.url($defaultImage->url()).'">', false)
        ->assertSee('<meta name="twitter:card" content="summary_large_image">', false);

    app(SeoOverrideService::class)->save(SeoSubjectType::Product, $product->id, null, null, false, null, $pageImage->id);
    $this->get(productUrl($product))->assertSee('<meta property="og:image" content="'.url($pageImage->url()).'">', false);

    // The media library will not delete an image the SEO module uses
    expect(app(MediaUploadService::class)->findMediaUsages($pageImage))->toBe(['SEO share image of Moon Lamp'])
        ->and(app(MediaUploadService::class)->findMediaUsages($defaultImage))->toBe(['SEO default share image']);
});

test('the site description is the home page\'s fallback only', function () {
    app(SeoSettingsService::class)->saveDefaults('Toys, lamps and gifts from Indian sellers.', null);

    $this->get(route('home'))->assertSee('<meta name="description" content="Toys, lamps and gifts from Indian sellers.">', false);

    $page = ContentPage::create(['title' => 'About Us', 'slug' => 'about-us', 'type' => PageType::Static, 'status' => PageStatus::Draft]);
    app(PagePublishService::class)->publish($page);
    $this->get(route('content.page', ['slug' => 'about-us']))->assertDontSee('Toys, lamps and gifts', false);
});

test('the SEO page saves patterns with a live example and lists pages with custom SEO', function () {
    $product = seoProduct();
    app(SeoOverrideService::class)->save(SeoSubjectType::Product, $product->id, 'Custom', null, true);
    $admin = seoAdmin(AdminPermissions::SEO_VIEW, AdminPermissions::SEO_MANAGE);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.seo.settings')
        ->assertSee('Moon Lamp')
        ->assertSee('HIDDEN')
        ->set('titlePatterns.product', '{title} from {brand}')
        ->assertSee('Moon Lamp from Glowco - ')
        ->set('titlePatterns.category', '{name} {price}')
        ->call('savePatterns')
        ->assertHasErrors('titlePatterns.category')
        ->set('titlePatterns.category', '')
        ->call('savePatterns')
        ->assertHasNoErrors();

    expect(app(SeoSettingsService::class)->pattern('product', 'title'))->toBe('{title} from {brand}');
});

test('the SEO editor saves a share image picked from the library', function () {
    $product = seoProduct();
    $image = seoMedia();

    Livewire::actingAs(seoAdmin(AdminPermissions::SEO_MANAGE), 'admin')
        ->test('admin.seo-editor')
        ->dispatch('open-seo-editor', type: 'product', key: $product->id)
        ->call('chooseImage', $image->id)
        ->assertSet('imageMediaId', $image->id)
        ->call('save')
        ->assertHasNoErrors();

    expect(SeoOverride::sole()->og_media_id)->toBe($image->id);
});

test('settings cached in an older shape still read with every key', function () {
    Cache::forever(SeoSettingsService::CACHE_KEY, ['google_verification' => 'abc', 'bing_verification' => null]);

    expect(app(SeoSettingsService::class)->get())->toMatchArray([
        'google_verification' => 'abc',
        'default_description' => null,
        'title_patterns' => [],
    ]);

    $this->get(route('home'))->assertOk();
});
