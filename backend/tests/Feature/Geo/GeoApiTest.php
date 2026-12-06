<?php

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

// /geo endpoints backed by Ola Maps (faked here). Answers are cached, so repeated pins cost one call.

beforeEach(function () {
    config(['maps.driver' => 'ola', 'maps.ola.key' => 'ola-test-key', 'maps.ola.base_url' => 'https://api.olamaps.io']);
});

function olaReverse(): array
{
    return ['status' => 'ok', 'results' => [[
        'formatted_address' => 'Plot 12, Sector 18, Noida, Uttar Pradesh 201301, India',
        'name' => 'Plot 12',
        'address_components' => [
            ['long_name' => 'Sector 18', 'types' => ['sublocality', 'sublocality_level_1']],
            ['long_name' => 'Noida', 'types' => ['locality']],
            ['long_name' => 'Gautam Buddha Nagar', 'types' => ['administrative_area_level_2']],
            ['long_name' => 'Uttar Pradesh', 'types' => ['administrative_area_level_1']],
            ['long_name' => '201301', 'types' => ['postal_code']],
        ],
    ]]];
}

it('turns a pin into an address and caches it', function () {
    Http::fake(['api.olamaps.io/places/v1/reverse-geocode*' => Http::response(olaReverse())]);

    $this->getJson('/api/v1/customer/geo/reverse?lat=28.5700&lng=77.3210')
        ->assertOk()
        ->assertExactJson(['data' => [
            'title' => 'Sector 18',
            'formatted' => 'Plot 12, Sector 18, Noida, Uttar Pradesh 201301, India',
            'city' => 'Noida',
            'state' => 'Uttar Pradesh',
            'postalCode' => '201301',
        ]]);
    $this->getJson('/api/v1/customer/geo/reverse?lat=28.57001&lng=77.32101')->assertOk();

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $r) => $r['latlng'] === '28.57,77.321' && $r['api_key'] === 'ola-test-key');
});

it('lists search suggestions, biased to the customer’s point', function () {
    Http::fake(['api.olamaps.io/places/v1/autocomplete*' => Http::response(['status' => 'ok', 'predictions' => [
        ['place_id' => 'ola-platform:abc', 'description' => 'Sector 18 Market, Noida, Uttar Pradesh', 'structured_formatting' => ['main_text' => 'Sector 18 Market', 'secondary_text' => 'Noida, Uttar Pradesh']],
        ['place_id' => 'ola-platform:def', 'description' => 'Sector 18, Faridabad, Haryana'],
        ['description' => 'no id, skipped'],
    ]])]);

    $this->getJson('/api/v1/customer/geo/autocomplete?q=sector%2018&lat=28.57&lng=77.32')
        ->assertOk()
        ->assertExactJson(['data' => [
            ['placeId' => 'ola-platform:abc', 'title' => 'Sector 18 Market', 'subtitle' => 'Noida, Uttar Pradesh'],
            ['placeId' => 'ola-platform:def', 'title' => 'Sector 18', 'subtitle' => 'Faridabad, Haryana'],
        ]]);

    Http::assertSent(fn (HttpRequest $r) => $r['input'] === 'sector 18' && $r['location'] === '28.57,77.32');
});

it('gives a picked suggestion its point', function () {
    Http::fake(['api.olamaps.io/places/v1/details*' => Http::response(['status' => 'ok', 'result' => [
        ...olaReverse()['results'][0],
        'geometry' => ['location' => ['lat' => 28.5706, 'lng' => 77.3261]],
    ]])]);

    $this->getJson('/api/v1/customer/geo/place/ola-platform:abc')
        ->assertOk()
        ->assertJsonPath('data.title', 'Sector 18')
        ->assertJsonPath('data.postalCode', '201301')
        ->assertJsonPath('data.location', ['lat' => 28.5706, 'lng' => 77.3261]);
});

it('says maps are unavailable without a key, or when Ola fails', function () {
    Http::fake(['api.olamaps.io/*' => Http::response(['error' => 'down'], 500)]);
    config(['maps.ola.key' => null]);

    $this->getJson('/api/v1/customer/geo/reverse?lat=28.5&lng=77.3')
        ->assertStatus(503)
        ->assertJsonPath('error.code', 'maps_unavailable');
    Http::assertNothingSent();

    config(['maps.ola.key' => 'ola-test-key']);
    $this->getJson('/api/v1/customer/geo/autocomplete?q=noida')
        ->assertStatus(503)
        ->assertJsonPath('error.code', 'maps_unavailable');
});

it('answers not found for an empty pin result', function () {
    Http::fake(['api.olamaps.io/*' => Http::response(['status' => 'ok', 'results' => []])]);

    $this->getJson('/api/v1/customer/geo/reverse?lat=10&lng=10')->assertNotFound()->assertJsonPath('error.code', 'not_found');
});

it('checks the input', function () {
    $this->getJson('/api/v1/customer/geo/autocomplete?q=a')->assertStatus(422);
    $this->getJson('/api/v1/customer/geo/reverse?lat=200&lng=10')->assertStatus(422);
});
