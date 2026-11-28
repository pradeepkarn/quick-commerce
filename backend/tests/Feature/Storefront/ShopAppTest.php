<?php

use App\Models\User;
use App\Services\CartService;
use Livewire\Livewire;

// The shop as a phone app: its own app details, a service worker with an offline page, and a menu at the bottom

test('the shop is its own installable app, separate from the maker app', function () {
    $shop = json_decode((string) file_get_contents(public_path('site.webmanifest')), true);
    $maker = json_decode((string) file_get_contents(public_path('maker.webmanifest')), true);

    expect($shop)->id->toBe('/')->scope->toBe('/')->display->toBe('standalone')
        ->and($shop['start_url'])->toStartWith('/')
        ->and(collect($shop['shortcuts'])->pluck('name')->all())->toBe(['Search', 'My orders', 'Cart'])
        ->and($maker['id'])->toBe('/maker')->and($maker['id'])->not->toBe($shop['id']);

    expect(file_get_contents(public_path('sw.js')))->toContain('/offline.html')->not->toContain('cache.put')
        ->and(file_exists(public_path('offline.html')))->toBeTrue();
});

test('shop pages have the phone menu, the app worker and the install card', function () {
    $this->get(route('home'))->assertOk()
        ->assertSee('data-test="shop-tabs"', false)->assertSee('data-test="shop-tab-search"', false)
        ->assertSee('href="/site.webmanifest"', false)->assertSee("register('/sw.js'", false)
        ->assertSee('data-test="install-app"', false)
        ->assertSee('x-on:open-search.window', false);

    // Signed in, the account pages have the same menu, Account lit up
    $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk()
        ->assertSee('data-test="shop-tabs"', false)->assertSee('data-test="shop-tab-account"', false);
});

test('the cart tab shows how many items are in the cart', function () {
    $cart = Mockery::mock(CartService::class);
    $cart->shouldReceive('count')->andReturn(3);
    app()->instance(CartService::class, $cart);

    Livewire::test('bottom-nav-cart')->assertSeeHtml('data-test="shop-tab-cart-count">3<');
});
