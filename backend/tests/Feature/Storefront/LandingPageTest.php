<?php

// The public landing page (docs/prompts/cleanup-and-saas.md, Decision D2): customers shop in the app

test('the landing page says what the service is and invites shops to sell', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertSee('data-test="landing"', false)
        ->assertSee(brand_name().': at your door in minutes', false)
        ->assertSee('List your shop')
        ->assertSee(route('seller.apply'), false);
});

test('old toy-shop addresses are gone', function (string $path) {
    $this->get($path)->assertNotFound();
})->with(['/llms.txt', '/sitemap.xml', '/personalised-led-lamps', '/wishlist', '/bulk-orders', '/sell', '/watch/1']);
