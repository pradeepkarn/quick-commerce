<?php

use App\Models\CustomerApiToken;
use App\Models\User;
use App\Services\CustomerApiTokenService;
use Illuminate\Support\Facades\Log;

it('signs in using the local log driver and revokes the token on logout', function () {
    config(['sms.enabled' => true, 'sms.driver' => 'log']);
    $phone = '9876500123';
    $code = null;
    Log::shouldReceive('info')->once()->withArgs(function (string $message) use ($phone, &$code) {
        if (! preg_match("/^Login OTP for {$phone}: (\\d{6})$/", $message, $matches)) {
            return false;
        }
        $code = $matches[1];

        return true;
    });

    $base = '/api/v1/customer';
    $requestId = $this->postJson("$base/auth/otp/send", ['phone' => $phone])
        ->assertOk()->assertJsonPath('data.otpLength', 6)->json('data.requestId');
    $challenge = ['requestId' => $requestId, 'phone' => $phone, 'otp' => $code, 'deviceName' => 'Local test'];
    $token = $this->postJson("$base/auth/otp/verify", $challenge)
        ->assertOk()->assertJsonPath('data.isNewUser', true)->json('data.token');
    expect(CustomerApiToken::sole()->token_hash)->toBe(hash('sha256', $token));
    $this->postJson("$base/auth/otp/verify", $challenge)->assertGone();
    $this->withToken($token)->getJson("$base/me")->assertOk()->assertJsonPath('data.phone', $phone);
    $user = User::wherePhone($phone)->firstOrFail();
    $user->forceFill(['email' => 'first@example.test', 'email_verified_at' => now()])->save();
    $this->patchJson("$base/me", ['name' => 'Local customer', 'email' => 'new@example.test'])
        ->assertOk()->assertJsonPath('data.name', 'Local customer');
    expect($user->refresh()->email_verified_at)->toBeNull();
    $this->postJson("$base/auth/logout")->assertNoContent();
    $this->getJson("$base/app/config")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
});

it('requires a live token for the profile and rejects an expired token on public routes', function () {
    $this->getJson('/api/v1/customer/me')->assertUnauthorized();
    $user = User::factory()->create();
    $token = app(CustomerApiTokenService::class)->issue($user, 'Local test');
    $token['record']->update(['expires_at' => now()->subMinute()]);
    $this->withToken($token['plain'])->getJson('/api/v1/customer/app/config')->assertUnauthorized();
});

it('tells the apps whether mobile-number sign-in is offered', function () {
    config(['sms.enabled' => false]);
    $this->getJson('/api/v1/customer/app/config')->assertOk()->assertJsonPath('data.features.phoneLogin', false);

    config(['sms.enabled' => true, 'sms.driver' => 'log']);
    $this->getJson('/api/v1/customer/app/config')->assertOk()->assertJsonPath('data.features.phoneLogin', true);
});
