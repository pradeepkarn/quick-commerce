<?php

use App\Enums\SellerStatus;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\CustomerApiTokenService;

// "Sell on WaahShop" in the customer app: a one-time link opens the seller application on the website, signed in as
// the same account, so a customer becomes a seller without a second account.

function applyLinkFor(object $test, User $user): string
{
    $token = app(CustomerApiTokenService::class)->issue($user, 'Test phone')['plain'];

    return $test->withToken($token)->postJson('/api/v1/customer/me/seller-apply-link')
        ->assertOk()->assertJsonPath('data.expiresInSec', 300)->json('data.url');
}

it('signs a phone customer in on the website and opens the seller application, once', function () {
    $customer = User::factory()->create(['email' => null, 'phone' => '9876500111', 'phone_verified_at' => now(), 'email_verified_at' => null]);
    $url = applyLinkFor($this, $customer);
    expect($url)->toStartWith(url('/seller/start/'));

    $this->get($url)->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($customer, 'web');
    $this->get(route('dashboard'))->assertRedirect(route('seller.apply'));
    $this->get(route('seller.apply'))->assertOk();

    // The link is used up
    auth('web')->logout();
    $this->get($url)->assertRedirect(route('login'));
    $this->assertGuest('web');
});

it('takes an existing seller to their panel, and replaces anyone already signed in on the browser', function () {
    $seller = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $other = User::factory()->create();
    $url = applyLinkFor($this, $seller->user);

    $this->actingAs($other, 'web')->get($url)->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($seller->user, 'web');
    $this->get(route('dashboard'))->assertRedirect(route('seller.dashboard'));
});

it('refuses expired links, made-up links, inactive and two-step accounts', function () {
    $customer = User::factory()->create();
    $url = applyLinkFor($this, $customer);
    $this->travel(6)->minutes();
    $this->get($url)->assertRedirect(route('login'));
    $this->travelBack();

    $this->get('/seller/start/'.str_repeat('a', 64))->assertRedirect(route('login'));
    $this->get('/seller/start/short')->assertNotFound();

    $inactive = User::factory()->create();
    $url = applyLinkFor($this, $inactive);
    $inactive->forceFill(['is_active' => false])->save();
    $this->get($url)->assertRedirect(route('login'));
    $this->assertGuest('web');

    $twoStep = User::factory()->create(['two_factor_confirmed_at' => now()]);
    $token = app(CustomerApiTokenService::class)->issue($twoStep, 'Test phone')['plain'];
    $this->withToken($token)->postJson('/api/v1/customer/me/seller-apply-link')->assertForbidden();
});

it('needs a signed-in customer for the link', function () {
    $this->postJson('/api/v1/customer/me/seller-apply-link')->assertUnauthorized();
});
