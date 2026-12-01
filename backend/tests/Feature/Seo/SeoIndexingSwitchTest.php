<?php

use App\Support\SeoData;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('SEO_INDEXING=true allows indexing outside production', function () {
    $this->app['env'] = 'local';
    config(['seo.indexing' => 'true']);

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('<meta name="robots" content="index, follow, max-image-preview:large">', false)
        ->assertHeaderMissing('X-Robots-Tag');

    $this->get('/robots.txt')->assertSee('Disallow: /admin/')->assertDontSee("Disallow: /\n", false);
});

test('without SEO_INDEXING only production is indexed', function () {
    config(['seo.indexing' => null]);

    $this->app['env'] = 'production';
    expect(SeoData::indexingAllowed())->toBeTrue();

    $this->app['env'] = 'staging';
    expect(SeoData::indexingAllowed())->toBeFalse();
    $this->get(route('home'))->assertSee('<meta name="robots" content="noindex, nofollow">', false);
});
