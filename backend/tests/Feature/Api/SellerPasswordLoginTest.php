<?php

use App\Enums\SellerStatus;
use App\Models\CustomerApiToken;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

/**
 * Seller app sign-in with the seller website's email and password (POST /api/v1/seller/auth/login).
 */
function sellerLogin(object $test, string $email, string $password = 'secret-pass-1'): mixed
{
    return $test->postJson('/api/v1/seller/auth/login', [
        'email' => $email,
        'password' => $password,
        'deviceName' => 'Test phone',
    ]);
}

test('an approved seller signs in with email and password and gets a seller token', function () {
    $seller = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $seller->user->forceFill(['email' => 'shop@example.com', 'password' => bcrypt('secret-pass-1')])->save();

    $res = sellerLogin($this, 'Shop@Example.com')->assertOk()
        ->assertJsonPath('data.user.isSeller', true)
        ->assertJsonPath('data.isNewUser', false);

    expect(CustomerApiToken::query()->where('user_id', $seller->user_id)->value('app'))->toBe('seller');
    $this->withToken($res->json('data.token'))->getJson('/api/v1/seller/me')->assertOk()
        ->assertJsonPath('data.email', 'shop@example.com');
});

test('a wrong password is refused, and repeated failures are rate limited', function () {
    $seller = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $seller->user->forceFill(['email' => 'shop@example.com', 'password' => bcrypt('secret-pass-1')])->save();
    RateLimiter::clear('seller-app-login:shop@example.com|127.0.0.1');

    foreach (range(1, 5) as $i) {
        sellerLogin($this, 'shop@example.com', 'wrong')->assertStatus(422)
            ->assertJsonPath('error.fields.email.0', 'Wrong email or password.');
    }

    sellerLogin($this, 'shop@example.com')->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    sellerLogin($this, 'nobody@example.com', 'x')->assertStatus(422);
});

test('customers, inactive and two-factor accounts cannot sign in to the seller app with a password', function () {
    User::factory()->create(['email' => 'buyer@example.com', 'password' => bcrypt('secret-pass-1')]);
    sellerLogin($this, 'buyer@example.com')->assertForbidden();

    $inactive = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $inactive->user->forceFill(['email' => 'off@example.com', 'password' => bcrypt('secret-pass-1'), 'is_active' => false])->save();
    sellerLogin($this, 'off@example.com')->assertForbidden();

    $twoFactor = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $twoFactor->user->forceFill(['email' => '2fa@example.com', 'password' => bcrypt('secret-pass-1'), 'two_factor_confirmed_at' => now()])->save();
    sellerLogin($this, '2fa@example.com')->assertForbidden();

    expect(CustomerApiToken::query()->count())->toBe(0);
});

test('password sign-in exists only on the seller API', function () {
    $this->postJson('/api/v1/customer/auth/login', ['email' => 'a@example.com', 'password' => 'x', 'deviceName' => 'x'])->assertNotFound();
    $this->postJson('/api/v1/rider/auth/login', ['email' => 'a@example.com', 'password' => 'x', 'deviceName' => 'x'])->assertNotFound();
});
