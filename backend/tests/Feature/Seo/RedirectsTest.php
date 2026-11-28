<?php

use App\Blog\Enums\BlogPostStatus;
use App\Blog\Models\BlogPost;
use App\Enums\ListingStatus;
use App\Models\Admin;
use App\Models\Category;
use App\Models\Vertical;
use App\SEO\Redirects\NotFoundLog;
use App\SEO\Redirects\RedirectPath;
use App\SEO\Redirects\SeoRedirect;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

/*
| Redirects and the 404 log (docs/prompts/redirects.md).
*/

test('addresses are written one way, so the same old address always finds its redirect', function () {
    expect(RedirectPath::normalise('https://www.khilauna.com/Shop/Products/?Category=Soft-Toys&utm_source=x'))
        ->toBe('shop/products?category=soft-toys&utm_source=x')
        ->and(RedirectPath::candidates('/shop/products?page=2&category=vehicles&utm_medium=ad'))
        ->toBe(['shop/products?category=vehicles&page=2&utm_medium=ad', 'shop/products?category=vehicles', 'shop/products']);
});

test('an admin redirect sends an old address on with 301 and counts the hit', function () {
    SeoRedirect::create(['source' => '/old-toy-page', 'target' => '/products?category=toys']);

    $this->get('/old-toy-page')->assertRedirect(url('/products?category=toys'))->assertStatus(301);
    $this->get('/Old-Toy-Page/?utm_source=insta')->assertStatus(301);

    expect(SeoRedirect::sole()->hits)->toBe(2)
        ->and(NotFoundLog::count())->toBe(0);
});

test('a temporary redirect, a gone page, a switched-off redirect and a self-redirect each behave as they should', function () {
    SeoRedirect::create(['source' => '/sale', 'target' => '/products', 'status_code' => 302]);
    SeoRedirect::create(['source' => '/discontinued-thing', 'target' => null, 'status_code' => 410]);
    SeoRedirect::create(['source' => '/paused-redirect', 'target' => '/products', 'is_active' => false]);
    SeoRedirect::create(['source' => '/loop', 'target' => '/loop']);

    $this->get('/sale')->assertStatus(302);
    $this->get('/discontinued-thing')->assertStatus(410);
    $this->get('/paused-redirect')->assertNotFound();
    $this->get('/loop')->assertNotFound();
});

test('real pages are never touched by redirects', function () {
    SeoRedirect::create(['source' => '/blog', 'target' => '/products']);

    $this->get('/blog')->assertOk();
});

test('old site addresses go to the matching page by built-in rules', function () {
    Category::create(['name' => 'Toys', 'slug' => 'toys']);
    $toys = Category::where('slug', 'toys')->first();
    Vertical::create(['category_id' => $toys->id, 'name' => 'Musical Toy', 'slug' => 'musical-toy', 'hsn_code' => '9503', 'gst_rate' => 12]);
    BlogPost::create(['title' => 'Where childhood becomes alive', 'slug' => 'where-childhood-becomes-alive', 'body' => str_repeat('Words. ', 30), 'status' => BlogPostStatus::Published, 'published_at' => now()->subDay()]);

    $cases = [
        '/index.html' => '/',
        '/about' => '/pages/about-us',
        '/contact' => '/pages/contact-us',
        '/faq' => '/pages/contact-us',
        '/auth' => '/login',
        '/shop' => '/products',
        '/shop/products?category=musical-toys&page=2' => '/products?vertical=musical-toy',
        '/shop/products?category=soft-toys' => '/products?category=toys',
        '/shop/products?category=condiments-sauces&page=3' => '/products',
        '/blogs/where-childhood-becomes-alive' => '/blog/where-childhood-becomes-alive',
        '/blogs/a-post-that-is-gone' => '/blog',
        '/shop/products/lord-ganesh-led-glow-lamp-blessings-divine-light-gkd1006' => '/products?q=lord+ganesh+led+glow+lamp+blessings',
        '/products/giftkidukan-table-lamp41hear-lamp-night-lamp-22-cm-multicolor' => '/products?q=table+lamp+night+lamp+multicolor',
    ];

    foreach ($cases as $old => $new) {
        $this->get($old)->assertStatus(301)->assertRedirect(url($new));
    }
});

test('an admin redirect overrides the built-in rule', function () {
    SeoRedirect::create(['source' => '/about', 'target' => '/pages/our-story']);

    $this->get('/about')->assertRedirect(url('/pages/our-story'));
});

test('addresses that still fail are logged with hits and where they came from; probes and files are not', function () {
    $this->get('/really-missing-page', ['referer' => 'https://google.com/'])->assertNotFound();
    $this->get('/really-missing-page')->assertNotFound();
    $this->get('/wp-admin/install.php')->assertClientError();
    $this->get('/.env')->assertClientError();
    $this->get('/storage/products/missing.jpg')->assertClientError();
    $this->post('/another-missing')->assertClientError();

    $log = NotFoundLog::sole();
    expect($log->path)->toBe('really-missing-page')
        ->and($log->hits)->toBe(2)
        ->and($log->last_referrer)->toBe('https://google.com/');
});

/**
 * @param  list<string>  $permissions
 */
function redirectAdmin(array $permissions): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create();
    $role = Role::create(['name' => 'Role_'.uniqid(), 'guard_name' => 'admin']);
    $role->syncPermissions($permissions);
    $admin->assignRole($role);

    return $admin;
}

test('admin turns a logged 404 into a redirect, which takes it off the list and fixes the address', function () {
    $this->get('/old-gift-page')->assertNotFound();
    $log = NotFoundLog::sole();
    $admin = redirectAdmin([AdminPermissions::SEO_VIEW, AdminPermissions::SEO_MANAGE]);

    Livewire::actingAs($admin, 'admin')->test('pages::admin.seo.redirects')
        ->set('tab', 'not-found')
        ->assertSee('/old-gift-page')
        ->call('newRedirect', $log->path, $log->id)
        ->assertSet('source', '/old-gift-page')
        ->set('target', '/products?category=toys')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Redirect saved');

    expect(SeoRedirect::sole())->origin->toBe('not_found_log')->created_by_admin_id->toBe($admin->id)
        ->and($log->fresh()->resolution)->toBe('redirected');

    $this->get('/old-gift-page')->assertRedirect(url('/products?category=toys'));
});

test('the form refuses duplicates, self-redirects and a missing target; Gone needs none', function () {
    SeoRedirect::create(['source' => '/taken', 'target' => '/products']);
    $page = Livewire::actingAs(redirectAdmin([AdminPermissions::SEO_VIEW, AdminPermissions::SEO_MANAGE]), 'admin')
        ->test('pages::admin.seo.redirects');

    $page->call('newRedirect')->set('source', '/Taken/')->set('target', '/blog')->call('save')->assertHasErrors('source');
    $page->call('newRedirect')->set('source', '/same')->set('target', '/same')->call('save')->assertHasErrors('target');
    $page->call('newRedirect')->set('source', '/needs-target')->call('save')->assertHasErrors('target');
    $page->call('newRedirect')->set('source', '/gone-for-good')->set('statusCode', 410)->call('save')->assertHasNoErrors();

    expect(SeoRedirect::where('source', 'gone-for-good')->value('status_code'))->toBe(410);
});

test('the address checker shows what happens to any URL', function () {
    $page = Livewire::actingAs(redirectAdmin([AdminPermissions::SEO_VIEW]), 'admin')->test('pages::admin.seo.redirects');

    $page->set('testAddress', 'https://www.khilauna.com/index.html')->call('test')
        ->assertSeeHtml('data-test="redirect-test-result"')->assertSee('built-in rule');
    $page->set('testAddress', '/nothing-like-this')->call('test')->assertSee('Page not found (404)');
});

test('staff with view only cannot change redirects', function () {
    $page = Livewire::actingAs(redirectAdmin([AdminPermissions::SEO_VIEW]), 'admin')->test('pages::admin.seo.redirects')
        ->assertDontSeeHtml('data-test="redirect-new-btn"');

    $page->call('newRedirect')->assertForbidden();
    expect(SeoRedirect::count())->toBe(0);
});

/*
| R2: old product addresses go to the product itself.
*/

test('an old product address goes to the product that clearly matches its name, preferring products on sale', function () {
    $bear = makeSearchableProduct(['title' => 'Wobbly Bear Rattle – Tipping and Tumbling Toy']);
    makeSearchableProduct(['title' => 'Teddy Bear Soft Toy']);
    $kakashi = makeSearchableProduct(['title' => 'Kakashi Hatake (Naruto) 3D Illusion Acrylic Night Lamp']);
    // Not on sale: loses a tie to the one on sale
    $held = makeSearchableProduct(['title' => 'Kakashi Hatake Table Lamp Old']);
    $held->listings()->update(['status' => ListingStatus::Inactive]);

    $urlFor = fn ($p) => url(route('product.show', ['slug' => $p->slug, 'upid' => $p->variants()->first()->upid], false));

    $this->get('/shop/products/wobbly-bear-adorable-tipping-tumbling-toy-khl1003')->assertStatus(301)->assertRedirect($urlFor($bear));
    // A code-like word keeps its name: "kakashi657"
    $this->get('/products/giftkidukan-3d-anime-hatake-kakashi657-acrylic-led-desk-table-lamp-16-cm')->assertRedirect($urlFor($kakashi));
});

test('an old address that is exactly a product\'s current address goes straight to it', function () {
    $lamp = makeSearchableProduct(['title' => 'Giftkidukan TABLE LAMP41hear-lamp Night Lamp']);

    $this->get('/products/'.$lamp->slug)
        ->assertRedirect(url(route('product.show', ['slug' => $lamp->slug, 'upid' => $lamp->variants()->first()->upid], false)));
});

test('when several products fit equally, the old address goes to a search showing them all', function () {
    makeSearchableProduct(['title' => 'Ganesh Ji 3D Night Lamp']);
    makeSearchableProduct(['title' => 'Ganesh Idol Night Lamp Gold']);

    $this->get('/shop/products/lord-ganesh-rgb-divine-led-night-lamp-gkd1017')->assertRedirect(url('/products?q=lord+ganesh+rgb+divine+led+night'));
});

test('the address check command reports where a list of addresses goes and fails while any still 404', function () {
    $file = 'storage/framework/testing/addresses.txt';
    @mkdir(base_path('storage/framework/testing'), 0777, true);
    file_put_contents(base_path($file), "# test\nhttps://www.khilauna.com/index.html\n/blogs/anything\n/totally-unknown-page\n");

    $this->artisan('seo:check-addresses', ['file' => $file])
        ->expectsOutputToContain('still 404: 1')
        ->assertExitCode(1);

    $this->artisan('seo:check-addresses', ['file' => $file, '--only-404' => true])
        ->expectsOutputToContain('/totally-unknown-page')
        ->assertExitCode(1);

    @unlink(base_path($file));
    expect(NotFoundLog::count())->toBe(0);
});

test('the not-found list suggests a product for an address that names one', function () {
    $bear = makeSearchableProduct(['title' => 'Wobbly Bear Rattle – Tipping and Tumbling Toy']);
    NotFoundLog::create(['path' => 'catalog/wobbly-bear-tipping-tumbling', 'hits' => 3, 'first_seen_at' => now(), 'last_seen_at' => now()]);
    $log = NotFoundLog::sole();

    Livewire::actingAs(redirectAdmin([AdminPermissions::SEO_VIEW, AdminPermissions::SEO_MANAGE]), 'admin')
        ->test('pages::admin.seo.redirects')
        ->set('tab', 'not-found')
        ->assertSee($bear->slug)
        ->call('newRedirect', $log->path, $log->id, route('product.show', ['slug' => $bear->slug, 'upid' => $bear->variants()->first()->upid], false))
        ->call('save')
        ->assertHasNoErrors();

    $this->get('/catalog/wobbly-bear-tipping-tumbling')->assertStatus(301);
});
