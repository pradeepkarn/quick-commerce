<?php

// The shop as a phone app: its own app details, a service worker with an offline page, and a menu at the bottom

test('the shop is its own installable app', function () {
    $shop = json_decode((string) file_get_contents(public_path('site.webmanifest')), true);

    expect($shop)->id->toBe('/')->scope->toBe('/')->display->toBe('standalone')
        ->and($shop['start_url'])->toStartWith('/')
        ->and(collect($shop['shortcuts'])->pluck('name')->all())->toBe(['Search', 'My orders', 'Cart']);

    expect(file_get_contents(public_path('sw.js')))->toContain('/offline.html')->not->toContain('cache.put')
        ->and(file_exists(public_path('offline.html')))->toBeTrue();
});
