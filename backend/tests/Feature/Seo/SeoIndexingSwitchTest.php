<?php

use App\SEO\SeoData;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('SEO_INDEXING=false turns indexing off everywhere, even in production', function () {
    $this->app['env'] = 'production';
    config(['seo.indexing' => 'false']);
    $product = makeSearchableProduct();
    $variant = $product->variants()->firstOrFail();

    $page = $this->get(route('product.show', ['slug' => $product->slug, 'upid' => $variant->upid]));
    $page->assertOk()
        ->assertSee('<meta name="robots" content="noindex, nofollow">', false)
        ->assertDontSee('content="index, follow', false)
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    $this->get(route('home'))->assertSee('<meta name="robots" content="noindex, nofollow">', false);

    $robots = $this->get('/robots.txt');
    $robots->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    expect($robots->getContent())->toBe("User-agent: *\nDisallow: /\n");

    $this->get(route('sitemap.index'))->assertHeader('X-Robots-Tag', 'noindex, nofollow');
});

test('SEO_INDEXING=true allows indexing outside production', function () {
    $this->app['env'] = 'local';
    config(['seo.indexing' => 'true']);

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('<meta name="robots" content="index, follow, max-image-preview:large">', false)
        ->assertHeaderMissing('X-Robots-Tag');

    $this->get('/robots.txt')->assertSee('Sitemap:')->assertDontSee("Disallow: /\n", false);
});

test('without SEO_INDEXING only production is indexed', function () {
    config(['seo.indexing' => null]);

    $this->app['env'] = 'production';
    expect(SeoData::indexingAllowed())->toBeTrue();

    $this->app['env'] = 'staging';
    expect(SeoData::indexingAllowed())->toBeFalse();
    $this->get(route('home'))->assertSee('<meta name="robots" content="noindex, nofollow">', false);
});

test('a page that is already noindex keeps saying so when indexing is on', function () {
    config(['seo.indexing' => 'true']);

    $this->get(route('cart'))->assertSee('<meta name="robots" content="noindex, follow">', false);
});
