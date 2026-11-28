<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;

/**
 * The Google One Tap popup on store pages (docs/google-login.md).
 */
beforeEach(function () {
    config(['services.google.client_id' => 'client-id', 'services.google.client_secret' => 'client-secret', 'services.google.one_tap' => true]);
});

/**
 * Google's answer when the credential is checked.
 *
 * @param  array<string, mixed>  $overrides
 */
function googleTokenSays(array $overrides = [], int $status = 200): void
{
    Http::fake(['oauth2.googleapis.com/tokeninfo*' => Http::response([
        'aud' => 'client-id', 'iss' => 'https://accounts.google.com', 'exp' => (string) (time() + 600),
        'sub' => 'g-777', 'email' => 'Meena@Gmail.com', 'email_verified' => 'true', 'name' => 'Meena Rao',
        ...$overrides,
    ], $status)]);
}

test('a visitor signs in with One Tap and comes back to the same page', function () {
    googleTokenSays();

    $this->postJson(route('login.google.one-tap'), ['credential' => 'header.payload.sig', 'return' => '/table-lamps?sort=newest'])
        ->assertOk()
        ->assertJson(['redirect' => url('/table-lamps?sort=newest')]);

    $user = User::where('google_id', 'g-777')->sole();
    expect($user->email)->toBe('meena@gmail.com')
        ->and($user->email_verified_at)->not->toBeNull();
    $this->assertAuthenticatedAs($user);
});

test('credentials that are not for us, not from Google, expired or without a verified email are refused', function (array $claims) {
    googleTokenSays($claims);

    $this->postJson(route('login.google.one-tap'), ['credential' => 'x.y.z'])->assertStatus(422);

    $this->assertGuest();
    expect(User::count())->toBe(0);
})->with([
    'another app' => [['aud' => 'someone-else']],
    'not Google' => [['iss' => 'https://evil.example']],
    'expired' => [['exp' => (string) (time() - 10)]],
    'unverified email' => [['email_verified' => 'false']],
]);

test('a credential Google rejects signs nobody in', function () {
    googleTokenSays([], 400);

    $this->postJson(route('login.google.one-tap'), ['credential' => 'bad'])->assertStatus(422);
    $this->assertGuest();
});

test('an account whose email was never verified is not taken over', function () {
    User::factory()->unverified()->create(['email' => 'meena@gmail.com']);
    googleTokenSays();

    $this->postJson(route('login.google.one-tap'), ['credential' => 'x.y.z'])->assertStatus(422);
    $this->assertGuest();
    expect(User::where('email', 'meena@gmail.com')->sole()->google_id)->toBeNull();
});

test('it only returns to pages on this site', function (string $return) {
    googleTokenSays();

    $this->postJson(route('login.google.one-tap'), ['credential' => 'x.y.z', 'return' => $return])
        ->assertOk()->assertJson(['redirect' => url('/')]);
})->with(['//evil.example/x', 'https://evil.example', '/\\evil.example']);

test('the popup loads on store pages for visitors only, never on sign-in pages, and not when switched off', function () {
    $this->get('/')->assertOk()->assertSeeHtml('data-test="google-one-tap"');
    $this->get(route('login'))->assertDontSeeHtml('data-test="google-one-tap"');

    $this->actingAs(User::factory()->create())->get('/')->assertDontSeeHtml('data-test="google-one-tap"');
    auth()->logout();

    config(['services.google.one_tap' => false]);
    $this->get('/')->assertDontSeeHtml('data-test="google-one-tap"');
    $this->postJson(route('login.google.one-tap'), ['credential' => 'x'])->assertNotFound();
});
