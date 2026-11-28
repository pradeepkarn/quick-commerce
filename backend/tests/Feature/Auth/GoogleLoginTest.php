<?php

use App\Models\User;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as GoogleUser;

beforeEach(function () {
    config(['services.google.client_id' => 'client-id', 'services.google.client_secret' => 'client-secret']);
});

/**
 * Make Google's callback return this account.
 */
function googleReturns(string $id, ?string $email, bool $verified = true, string $name = 'Asha Verma'): void
{
    $google = (new GoogleUser)
        ->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $verified, 'name' => $name])
        ->map(['id' => $id, 'email' => $email, 'name' => $name]);

    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('user')->andReturn($google);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
}

test('the button sends the customer to Google', function () {
    $this->get(route('login'))->assertSee('Continue with Google');

    $this->get(route('login.google'))->assertRedirectContains('accounts.google.com');
});

test('a new Google account creates a verified customer and signs them in', function () {
    googleReturns('g-123', 'Asha@Gmail.com');

    $this->get(route('login.google.callback', ['code' => 'x', 'state' => 'y']))->assertRedirect(url(config('fortify.home')));

    $user = User::where('google_id', 'g-123')->sole();
    expect($user->email)->toBe('asha@gmail.com')
        ->and($user->name)->toBe('Asha Verma')
        ->and($user->email_verified_at)->not->toBeNull();
    $this->assertAuthenticatedAs($user);
});

test('the same Google account signs into its customer again, even after an email change', function () {
    $user = User::factory()->create(['email' => 'old@example.com']);
    $user->forceFill(['google_id' => 'g-123'])->save();
    googleReturns('g-123', 'new@gmail.com');

    $this->get(route('login.google.callback'))->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect(User::count())->toBe(1);
});

test('an existing customer with the same verified email is linked to Google', function () {
    $user = User::factory()->create(['email' => 'asha@gmail.com', 'email_verified_at' => now()]);
    googleReturns('g-123', 'ASHA@gmail.com');

    $this->get(route('login.google.callback'))->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->google_id)->toBe('g-123');
});

test('an account whose email was never verified is not taken over through Google', function () {
    $squatter = User::factory()->unverified()->create(['email' => 'asha@gmail.com']);
    googleReturns('g-123', 'asha@gmail.com');

    $this->get(route('login.google.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', fn ($s) => str_contains($s, 'already exists'));

    $this->assertGuest();
    expect($squatter->fresh()->google_id)->toBeNull();
});

test('a Google account without a verified email is refused', function () {
    googleReturns('g-123', 'asha@gmail.com', verified: false);

    $this->get(route('login.google.callback'))->assertRedirect(route('login'))->assertSessionHas('status');

    $this->assertGuest();
    expect(User::count())->toBe(0);
});

test('cancelling at Google, or an expired sign-in, goes back to the login page', function () {
    $this->get(route('login.google.callback', ['error' => 'access_denied']))
        ->assertRedirect(route('login'))->assertSessionHas('status', 'Google sign-in was cancelled.');

    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('user')->andThrow(new InvalidStateException);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $this->get(route('login.google.callback'))->assertRedirect(route('login'))->assertSessionHas('status');
    $this->assertGuest();
});

test('a deactivated customer is not signed in through Google', function () {
    $inactive = User::factory()->create(['email' => 'off@gmail.com', 'is_active' => false]);
    $inactive->forceFill(['google_id' => 'g-off'])->save();
    googleReturns('g-off', 'off@gmail.com');

    $this->get(route('login.google.callback'))->assertRedirect(route('login'))->assertSessionHas('status', fn ($s) => str_contains($s, 'deactivated'));
    $this->assertGuest();
});

test('customers with two-factor authentication still get its challenge after Google', function () {
    $secured = User::factory()->create(['email' => 'safe@gmail.com']);
    $secured->forceFill(['google_id' => 'g-2fa', 'two_factor_secret' => encrypt('s'), 'two_factor_confirmed_at' => now()])->save();
    googleReturns('g-2fa', 'safe@gmail.com');
    $this->get(route('login.google.callback'))->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
});

test('without Google keys the button and routes are off', function () {
    config(['services.google.client_id' => null]);

    $this->get(route('login'))->assertDontSee('Continue with Google');
    $this->get(route('login.google'))->assertNotFound();
    $this->get(route('login.google.callback'))->assertNotFound();
});
