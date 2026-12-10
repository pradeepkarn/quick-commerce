<?php

use App\Models\CustomerCart;
use App\Models\User;
use App\Services\CustomerApiTokenService;
use Illuminate\Support\Facades\Log;

// Items added as a guest stay in the cart after signing in with the phone code (checkout sends guests to sign in).

beforeEach(function () {
    config(['catalog.declarations_required_from' => null, 'sms.enabled' => true, 'sms.driver' => 'log']);
    $this->product = makeSearchableProduct(['selling_price' => 25000, 'mrp' => 30000, 'stock' => 10]);
    $this->variantId = $this->product->variants()->first()->id;
    $this->storeId = $this->product->variants()->firstOrFail()->listings()->firstOrFail()->store_id;
    $this->device = 'device-guest-merge-1';
});

function guestApi($test)
{
    return $test->withHeaders(['X-Store-Id' => $test->storeId, 'X-Device-Id' => $test->device]);
}

function signInWithCode($test, string $phone): string
{
    $code = null;
    Log::shouldReceive('info')->once()->withArgs(function (string $message) use (&$code) {
        if (! preg_match('/^Login OTP for \d+: (\d{6})$/', $message, $m)) {
            return false;
        }
        $code = $m[1];

        return true;
    });

    $requestId = guestApi($test)->postJson('/api/v1/customer/auth/otp/send', ['phone' => $phone])->assertOk()->json('data.requestId');

    return guestApi($test)->postJson('/api/v1/customer/auth/otp/verify', [
        'requestId' => $requestId, 'phone' => $phone, 'otp' => $code, 'deviceName' => 'Test phone',
    ])->assertOk()->json('data.token');
}

test('the guest cart moves to the account on sign-in', function () {
    guestApi($this)->putJson("/api/v1/customer/cart/items/{$this->variantId}", ['qty' => 2])->assertOk();

    $token = signInWithCode($this, '9876500201');

    $cart = guestApi($this)->withToken($token)->getJson('/api/v1/customer/cart')->assertOk()->json('data');
    expect(collect($cart['items'])->sum('qty'))->toBe(2)
        ->and(CustomerCart::query()->where('owner_key', 'd:'.$this->device)->exists())->toBeFalse();
});

test('an existing account cart is combined, keeping the larger quantity', function () {
    $user = User::factory()->create(['phone' => '9876500202']);
    $own = app(CustomerApiTokenService::class)->issue($user, 'Old phone')['plain'];
    $this->withHeaders(['X-Store-Id' => $this->storeId, 'X-Device-Id' => 'other-device'])->withToken($own)
        ->putJson("/api/v1/customer/cart/items/{$this->variantId}", ['qty' => 1])->assertOk();
    $this->app['auth']->forgetGuards();
    $this->flushHeaders();

    guestApi($this)->putJson("/api/v1/customer/cart/items/{$this->variantId}", ['qty' => 3])->assertOk();

    $token = signInWithCode($this, '9876500202');

    $cart = guestApi($this)->withToken($token)->getJson('/api/v1/customer/cart')->assertOk()->json('data');
    expect(collect($cart['items'])->sum('qty'))->toBe(3)
        ->and(CustomerCart::query()->where('owner_key', 'u:'.$user->id)->count())->toBe(1)
        ->and(CustomerCart::query()->where('owner_key', 'd:'.$this->device)->exists())->toBeFalse();
});
