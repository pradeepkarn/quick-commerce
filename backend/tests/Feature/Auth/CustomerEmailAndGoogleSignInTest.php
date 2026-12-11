<?php

use App\Enums\SellerStatus;
use App\Mail\SignInCodeMail;
use App\Models\CustomerApiToken;
use App\Models\CustomerCart;
use App\Models\SellerProfile;
use App\Models\User;
use App\Stores\Enums\StoreStaffRole;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

// Customer app sign-in with an emailed code or with Google, next to the phone code. An existing account is found by
// email only when that account confirmed its email.

const CUSTOMER_API = '/api/v1/customer';
const GOOGLE_CLIENT = 'test-web-client.apps.googleusercontent.com';

beforeEach(function () {
    Mail::fake();
    config(['services.google.client_ids' => [GOOGLE_CLIENT]]);
});

/**
 * Ask for a code and return [requestId, the code from the email].
 *
 * @return array{0: string, 1: string}
 */
function emailCodeFor($test, string $email): array
{
    $requestId = $test->postJson(CUSTOMER_API.'/auth/email/send', ['email' => $email])
        ->assertOk()->assertJsonPath('data.otpLength', 6)->json('data.requestId');
    $code = null;
    Mail::assertSent(SignInCodeMail::class, function (SignInCodeMail $mail) use ($email, &$code) {
        $code = $mail->code;

        return $mail->hasTo(mb_strtolower(trim($email)));
    });

    return [$requestId, (string) $code];
}

function fakeGoogle(array $claims = [], int $status = 200): void
{
    Http::fake(['oauth2.googleapis.com/*' => Http::response(array_merge([
        'iss' => 'https://accounts.google.com',
        'aud' => GOOGLE_CLIENT,
        'sub' => '1122334455',
        'email' => 'asha@gmail.com',
        'email_verified' => 'true',
        'name' => 'Asha Verma',
        'exp' => (string) (time() + 600),
    ], $claims), $status)]);
}

it('signs a new customer up with an emailed code and the code works only once', function () {
    [$requestId, $code] = emailCodeFor($this, ' Asha@Example.TEST ');
    $body = ['email' => 'asha@example.test', 'requestId' => $requestId, 'otp' => $code, 'deviceName' => 'Test phone'];

    $token = $this->postJson(CUSTOMER_API.'/auth/email/verify', $body)
        ->assertOk()->assertJsonPath('data.isNewUser', true)
        ->assertJsonPath('data.user.email', 'asha@example.test')->assertJsonPath('data.user.phone', null)
        ->json('data.token');

    $user = User::where('email', 'asha@example.test')->sole();
    expect($user->email_verified_at)->not->toBeNull()
        ->and(CustomerApiToken::sole()->app)->toBe(CustomerApiToken::APP_CUSTOMER);
    $this->withToken($token)->getJson(CUSTOMER_API.'/me')->assertOk()->assertJsonPath('data.email', 'asha@example.test');
    $this->postJson(CUSTOMER_API.'/auth/email/verify', $body)->assertGone();
});

it('signs into the existing account whose email is confirmed', function () {
    $user = User::factory()->create(['email' => 'ravi@example.test', 'phone' => '9876500999', 'email_verified_at' => now()]);
    [$requestId, $code] = emailCodeFor($this, 'ravi@example.test');

    $this->postJson(CUSTOMER_API.'/auth/email/verify', ['email' => 'ravi@example.test', 'requestId' => $requestId, 'otp' => $code, 'deviceName' => 'Test phone'])
        ->assertOk()->assertJsonPath('data.isNewUser', false)
        ->assertJsonPath('data.user.id', (string) $user->id)->assertJsonPath('data.user.phone', '9876500999');
    expect(User::count())->toBe(1);
});

it('does not open an account that only typed the email in without confirming it', function () {
    User::factory()->create(['email' => 'typed@example.test', 'email_verified_at' => null]);
    [$requestId, $code] = emailCodeFor($this, 'typed@example.test');

    $this->postJson(CUSTOMER_API.'/auth/email/verify', ['email' => 'typed@example.test', 'requestId' => $requestId, 'otp' => $code, 'deviceName' => 'Test phone'])
        ->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    expect(CustomerApiToken::count())->toBe(0);
});

it('rejects a wrong email code, then a guessed-out code expires', function () {
    [$requestId, $code] = emailCodeFor($this, 'guess@example.test');
    $wrong = $code === '000000' ? '111111' : '000000';
    $body = ['email' => 'guess@example.test', 'requestId' => $requestId, 'otp' => $wrong, 'deviceName' => 'Test phone'];

    $this->postJson(CUSTOMER_API.'/auth/email/verify', $body)->assertStatus(422)->assertJsonPath('error.code', 'otp_invalid');
    foreach (range(1, 4) as $_) {
        $this->postJson(CUSTOMER_API.'/auth/email/verify', $body);
    }
    $this->postJson(CUSTOMER_API.'/auth/email/verify', [...$body, 'otp' => $code])->assertGone()->assertJsonPath('error.code', 'otp_expired');
});

it('limits how fast codes can be resent and checks the address', function () {
    $this->postJson(CUSTOMER_API.'/auth/email/send', ['email' => 'not-an-email'])->assertUnprocessable();
    $this->postJson(CUSTOMER_API.'/auth/email/send', ['email' => 'fast@example.test'])->assertOk();
    $this->postJson(CUSTOMER_API.'/auth/email/send', ['email' => 'fast@example.test'])
        ->assertStatus(429)->assertJsonPath('error.code', 'otp_throttled');
});

it('signs a new customer up with Google, then finds them by their Google account', function () {
    fakeGoogle();

    $this->postJson(CUSTOMER_API.'/auth/google', ['idToken' => 'google-id-token', 'deviceName' => 'Test phone'])
        ->assertOk()->assertJsonPath('data.isNewUser', true)
        ->assertJsonPath('data.user.name', 'Asha Verma')->assertJsonPath('data.user.email', 'asha@gmail.com');
    $user = User::sole();
    expect($user->google_id)->toBe('1122334455')->and($user->email_verified_at)->not->toBeNull();

    // Changed Gmail address: still the same account
    fakeGoogle(['email' => 'asha.new@gmail.com']);
    $this->postJson(CUSTOMER_API.'/auth/google', ['idToken' => 'google-id-token', 'deviceName' => 'Test phone'])
        ->assertOk()->assertJsonPath('data.isNewUser', false)->assertJsonPath('data.user.id', (string) $user->id);
    expect(User::count())->toBe(1);
});

it('links Google to the existing account with the same confirmed email and keeps its name', function () {
    $user = User::factory()->create(['name' => 'Asha', 'email' => 'asha@gmail.com', 'email_verified_at' => now()]);
    fakeGoogle();

    $this->postJson(CUSTOMER_API.'/auth/google', ['idToken' => 'google-id-token', 'deviceName' => 'Test phone'])
        ->assertOk()->assertJsonPath('data.isNewUser', false)->assertJsonPath('data.user.name', 'Asha');
    expect($user->refresh()->google_id)->toBe('1122334455');
});

it('refuses Google tokens for another app, with an unverified email, expired or rejected by Google', function (array $claims, int $status) {
    fakeGoogle($claims, $status);

    $this->postJson(CUSTOMER_API.'/auth/google', ['idToken' => 'google-id-token', 'deviceName' => 'Test phone'])
        ->assertUnauthorized();
    expect(User::count())->toBe(0);
})->with([
    'another app' => [['aud' => 'someone-else.apps.googleusercontent.com'], 200],
    'unverified email' => [['email_verified' => 'false'], 200],
    'expired' => [['exp' => (string) (time() - 10)], 200],
    'not from Google' => [['iss' => 'evil.example'], 200],
    'rejected by Google' => [[], 400],
]);

it('refuses Google sign-in when the email sits unconfirmed on another account', function () {
    User::factory()->create(['email' => 'asha@gmail.com', 'email_verified_at' => null]);
    fakeGoogle();

    $this->postJson(CUSTOMER_API.'/auth/google', ['idToken' => 'google-id-token', 'deviceName' => 'Test phone'])
        ->assertForbidden();
});

it('says Google sign-in is off when no client is set up', function () {
    config(['services.google.client_ids' => []]);

    $this->postJson(CUSTOMER_API.'/auth/google', ['idToken' => 'google-id-token', 'deviceName' => 'Test phone'])
        ->assertForbidden();
});

it('keeps the guest cart after signing in with Google', function () {
    config(['catalog.declarations_required_from' => null]);
    $product = makeSearchableProduct(['selling_price' => 25000, 'mrp' => 30000, 'stock' => 10]);
    $variant = $product->variants()->firstOrFail();
    $storeId = $variant->listings()->firstOrFail()->store_id;
    $guest = ['X-Store-Id' => $storeId, 'X-Device-Id' => 'device-google-1'];
    $this->withHeaders($guest)->putJson(CUSTOMER_API."/cart/items/{$variant->id}", ['qty' => 2])->assertOk();
    fakeGoogle();

    $token = $this->withHeaders($guest)->postJson(CUSTOMER_API.'/auth/google', ['idToken' => 'google-id-token', 'deviceName' => 'Test phone'])
        ->assertOk()->json('data.token');

    $this->withHeaders(['X-Store-Id' => $storeId])->withToken($token)->getJson(CUSTOMER_API.'/cart')
        ->assertOk()->assertJsonPath('data.items.0.qty', 2);
    expect(CustomerCart::where('owner_key', 'like', 'd:%')->count())->toBe(0);
});

it('renders the sign-in code email', function () {
    $mail = new SignInCodeMail('482913', 10);

    expect($mail->render())->toContain('482913')->toContain('10 minutes')
        ->and($mail->envelope()->subject)->toStartWith('482913 is your ');
});

it('signs an existing seller into the seller app with Google, with a seller token', function () {
    $seller = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $seller->user->forceFill(['email' => 'asha@gmail.com', 'email_verified_at' => now()])->save();
    fakeGoogle();

    $token = $this->postJson('/api/v1/seller/auth/google', ['idToken' => 'google-id-token', 'deviceName' => 'Test phone'])
        ->assertOk()->assertJsonPath('data.isNewUser', false)->assertJsonPath('data.user.isSeller', true)
        ->json('data.token');

    expect(CustomerApiToken::sole()->app)->toBe(CustomerApiToken::APP_SELLER)
        ->and($seller->user->refresh()->google_id)->toBe('1122334455');
    $this->withToken($token)->getJson('/api/v1/seller/me')->assertOk()->assertJsonPath('data.email', 'asha@gmail.com');
});

it('never creates an account from the seller app, and refuses customers there', function () {
    fakeGoogle();
    $this->postJson('/api/v1/seller/auth/google', ['idToken' => 'google-id-token', 'deviceName' => 'Test phone'])
        ->assertForbidden();
    expect(User::count())->toBe(0);

    User::factory()->create(['email' => 'asha@gmail.com', 'email_verified_at' => now()]);
    $this->postJson('/api/v1/seller/auth/google', ['idToken' => 'google-id-token', 'deviceName' => 'Test phone'])
        ->assertForbidden();
    expect(CustomerApiToken::count())->toBe(0);
});

it('lets store staff sign into the seller app with Google', function () {
    $staff = User::factory()->create(['email' => 'asha@gmail.com', 'email_verified_at' => now()]);
    testStore(SellerProfile::factory()->approved()->create()->id)->staff()->create(['user_id' => $staff->id, 'role' => StoreStaffRole::Manager]);
    fakeGoogle();

    $this->postJson('/api/v1/seller/auth/google', ['idToken' => 'google-id-token', 'deviceName' => 'Test phone'])
        ->assertOk()->assertJsonPath('data.user.isSeller', true);
});
