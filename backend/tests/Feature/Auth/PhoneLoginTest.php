<?php

use App\Helpdesk\Enums\TicketCategory;
use App\Helpdesk\Services\HelpdeskService;
use App\Models\User;
use App\PhoneAuth\Contracts\SmsSender;
use App\PhoneAuth\Drivers\LogSmsSender;
use App\PhoneAuth\Drivers\Msg91SmsSender;
use App\PhoneAuth\Drivers\TwoFactorSmsSender;
use App\PhoneAuth\Exceptions\OtpThrottledException;
use App\PhoneAuth\Services\PhoneOtpService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * An SMS sender that keeps the codes instead of sending them.
 */
class FakeSmsSender implements SmsSender
{
    /** @var array<string, string> */
    public array $sent = [];

    public bool $fail = false;

    public function sendOtp(string $phone, string $code): void
    {
        if ($this->fail) {
            throw new RuntimeException('provider down');
        }
        $this->sent[$phone] = $code;
    }

    public function deliversToPhones(): bool
    {
        return true;
    }
}

beforeEach(function () {
    config(['sms.enabled' => true]);
    $this->sms = new FakeSmsSender;
    app()->instance(SmsSender::class, $this->sms);
});

test('a new number gets a code, then a name creates a signed-in customer without an email', function () {
    $page = Livewire::test('pages::auth.phone-login')
        ->set('phone', '+91 98765-43210')
        ->call('sendCode')
        ->assertHasNoErrors()
        ->assertSet('step', 'code')
        ->assertSet('sentTo', '9876543210');

    $page->set('code', $this->sms->sent['9876543210'])
        ->call('verifyCode')
        ->assertHasNoErrors()
        ->assertSet('step', 'details')
        ->set('name', 'Asha Verma')
        ->call('createAccount')
        ->assertRedirect(config('fortify.home'));

    $user = User::where('phone', '9876543210')->sole();
    expect($user->name)->toBe('Asha Verma')
        ->and($user->email)->toBeNull()
        ->and($user->phone_verified_at)->not->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeTrue();
    $this->assertAuthenticatedAs($user);
});

test('an existing customer with that number is signed in directly', function () {
    $user = User::factory()->create(['phone' => '9876543210']);

    $page = Livewire::test('pages::auth.phone-login')->set('phone', '9876543210')->call('sendCode');
    $page->set('code', $this->sms->sent['9876543210'])->call('verifyCode')->assertRedirect(config('fortify.home'));

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->phone_verified_at)->not->toBeNull();
});

test('wrong codes are refused and the code dies after too many tries', function () {
    $page = Livewire::test('pages::auth.phone-login')->set('phone', '9876543210')->call('sendCode');
    $right = $this->sms->sent['9876543210'];
    $wrong = $right === '000000' ? '111111' : '000000';

    for ($i = 1; $i < config('sms.max_attempts'); $i++) {
        $page->set('code', $wrong)->call('verifyCode')->assertHasErrors('code')->assertSee('not right');
    }
    $page->set('code', $wrong)->call('verifyCode')->assertSee('Ask for a new one');

    // Even the right code no longer works
    $page->set('code', $right)->call('verifyCode')->assertHasErrors('code');
    $this->assertGuest();
});

test('a code expires', function () {
    $page = Livewire::test('pages::auth.phone-login')->set('phone', '9876543210')->call('sendCode');

    $this->travel(config('sms.otp_ttl_minutes') + 1)->minutes();

    $page->set('code', $this->sms->sent['9876543210'])->call('verifyCode')->assertHasErrors('code');
    $this->assertGuest();
});

test('sending is limited per number and per IP address', function () {
    $otp = app(PhoneOtpService::class);
    $otp->send('9876543210', '10.0.0.1');

    expect(fn () => $otp->send('9876543210', '10.0.0.1'))->toThrow(OtpThrottledException::class, 'wait');

    // After the resend wait, the hourly cap still applies
    for ($i = 1; $i < config('sms.max_sends_per_number_per_hour'); $i++) {
        RateLimiter::clear('otp:resend:9876543210');
        $otp->send('9876543210', '10.0.0.1');
    }
    RateLimiter::clear('otp:resend:9876543210');
    expect(fn () => $otp->send('9876543210', '10.0.0.1'))->toThrow(OtpThrottledException::class, 'Too many codes for this number');

    // One address cannot spray codes at many numbers
    for ($n = 0; $n < config('sms.max_sends_per_ip_per_hour') - config('sms.max_sends_per_number_per_hour'); $n++) {
        $otp->send('70000000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), '10.0.0.1');
    }
    expect(fn () => $otp->send('8888888888', '10.0.0.1'))->toThrow(OtpThrottledException::class, 'Too many codes requested');
});

test('numbers are normalised and anything that is not an Indian mobile is refused', function () {
    expect(PhoneOtpService::normalize('+91 98765 43210'))->toBe('9876543210')
        ->and(PhoneOtpService::normalize('098765-43210'))->toBe('9876543210')
        ->and(PhoneOtpService::normalize('919876543210'))->toBe('9876543210')
        ->and(PhoneOtpService::normalize('5876543210'))->toBeNull()
        ->and(PhoneOtpService::normalize('98765'))->toBeNull();

    Livewire::test('pages::auth.phone-login')->set('phone', '12345')->call('sendCode')
        ->assertHasErrors('phone')->assertSet('step', 'phone');
    expect($this->sms->sent)->toBe([]);
});

test('a deactivated customer is not signed in', function () {
    User::factory()->create(['phone' => '9876543210', 'is_active' => false]);

    $page = Livewire::test('pages::auth.phone-login')->set('phone', '9876543210')->call('sendCode');
    $page->set('code', $this->sms->sent['9876543210'])->call('verifyCode')->assertHasErrors('phone')->assertSee('deactivated');

    $this->assertGuest();
});

test('customers with two-factor authentication still go through its challenge', function () {
    $user = User::factory()->create(['phone' => '9876543210']);
    $user->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();

    $page = Livewire::test('pages::auth.phone-login')->set('phone', '9876543210')->call('sendCode');
    $page->set('code', $this->sms->sent['9876543210'])->call('verifyCode')->assertRedirect(route('two-factor.login'));

    $this->assertGuest();
    expect(session('login.id'))->toBe($user->id);
});

test('account creation needs a recently verified number', function () {
    $page = Livewire::test('pages::auth.phone-login')->set('phone', '9876543210')->call('sendCode');
    $page->set('code', $this->sms->sent['9876543210'])->call('verifyCode')->assertSet('step', 'details');

    $this->travel(11)->minutes();

    $page->set('name', 'Late Comer')->call('createAccount')->assertSet('step', 'phone')->assertHasErrors('phone');
    expect(User::where('phone', '9876543210')->exists())->toBeFalse();
});

test('a provider failure shows a message and keeps no code', function () {
    $this->sms->fail = true;

    Livewire::test('pages::auth.phone-login')->set('phone', '9876543210')->call('sendCode')
        ->assertHasErrors('phone')->assertSet('step', 'phone')->assertSee('could not send the code');

    expect(app(PhoneOtpService::class)->hasPendingCode('9876543210'))->toBeFalse();
});

test('mobile login is hidden on production until a real SMS provider is set', function () {
    app()->instance(SmsSender::class, new LogSmsSender);
    $this->app['env'] = 'production';

    $this->get(route('login.phone'))->assertNotFound();
    $this->get(route('login'))->assertSee('Log in to your account')->assertDontSee('phone-input', false);
    $this->get(route('register'))->assertSee('Create an account')->assertDontSee('phone-input', false);

    app()->instance(SmsSender::class, $this->sms);
    $this->get(route('login'))->assertSee('Log in or sign up')->assertSee('phone-input', false);
});

test('log in and sign up switch between mobile and email, one form at a time', function () {
    // Which form starts hidden, before any JavaScript runs
    $hidden = fn (string $tab) => '/x-show="tab === \''.$tab.'\'"\s+style="display: none"/';

    foreach (['login', 'register'] as $page) {
        $html = $this->get(route($page))->assertOk()->assertSee('data-test="tab-mobile"', false)->getContent();
        expect($html)->toContain("x-data=\"{ tab: 'mobile' }\"")
            ->toMatch($hidden('email'))
            ->not->toMatch($hidden('mobile'));
    }

    // A failed email login comes back on the email form, with the mobile form hidden
    $this->from(route('login'))->post(route('login.store'), ['email' => 'nobody@example.com', 'password' => 'wrong']);
    expect($this->get(route('login'))->getContent())
        ->toContain("x-data=\"{ tab: 'email' }\"")
        ->toMatch($hidden('mobile'));
});

test('mobile login is off unless switched on, and the pages are email-only then', function () {
    config(['sms.enabled' => false]);

    $this->get(route('login.phone'))->assertNotFound();
    $this->get(route('login'))->assertSee('Log in to your account')->assertDontSee('data-test="tab-mobile"', false)->assertDontSee('phone-input', false);
    $this->get(route('register'))->assertSee('Create an account')->assertDontSee('phone-input', false);
    expect(config('sms.enabled'))->toBeFalse();
});

test('MSG91 and 2Factor are called with the number and code', function () {
    Http::fake([
        'control.msg91.com/*' => Http::response(['type' => 'success']),
        '2factor.in/*' => Http::response(['Status' => 'Success', 'Details' => 'sid']),
    ]);

    (new Msg91SmsSender('auth-key', 'tpl-1'))->sendOtp('9876543210', '123456');
    (new TwoFactorSmsSender('api-key', 'OTP1'))->sendOtp('9876543210', '123456');

    Http::assertSent(fn ($r) => str_starts_with($r->url(), Msg91SmsSender::ENDPOINT)
        && $r->hasHeader('authkey', 'auth-key')
        && str_contains($r->url(), 'mobile=919876543210') && str_contains($r->url(), 'otp=123456') && str_contains($r->url(), 'template_id=tpl-1'));
    Http::assertSent(fn ($r) => $r->url() === 'https://2factor.in/API/V1/api-key/SMS/919876543210/123456/OTP1');
});

test('a provider refusing the message becomes an error', function () {
    Http::fake([
        'control.msg91.com/*' => Http::response(['type' => 'error', 'message' => 'Invalid template']),
        '2factor.in/*' => Http::response(['Status' => 'Error', 'Details' => 'Invalid API key'], 400),
    ]);

    expect(fn () => (new Msg91SmsSender('k', 't'))->sendOtp('9876543210', '1'))->toThrow(RuntimeException::class, 'Invalid template')
        ->and(fn () => (new TwoFactorSmsSender('k', 'OTP1'))->sendOtp('9876543210', '1'))->toThrow(RuntimeException::class, 'Invalid API key');
});

test('a customer without an email can order and open support tickets', function () {
    $user = User::factory()->create(['email' => null, 'phone' => '9876543210', 'phone_verified_at' => now()]);

    $ticket = app(HelpdeskService::class)->openCustomerTicket($user, TicketCategory::cases()[0], 'Where is my order?', 'It has not arrived.');
    expect($ticket->requester_email)->toBe('');

    $this->actingAs($user)->get(route('profile.edit'))->assertOk()->assertSee('+91 9876543210');
});

test('the profile page lets a mobile-number customer leave email empty', function () {
    $user = User::factory()->create(['email' => null, 'phone' => '9876543210', 'phone_verified_at' => now()]);

    Livewire::actingAs($user)->test('pages::settings.profile')
        ->set('name', 'New Name')
        ->set('email', '')
        ->call('updateProfileInformation')
        ->assertHasNoErrors();

    expect($user->fresh()->name)->toBe('New Name')->and($user->fresh()->email)->toBeNull();
});
