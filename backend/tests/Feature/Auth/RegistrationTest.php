<?php

use App\Models\Rider;
use App\Models\SellerProfile;
use App\Models\User;
use App\Stores\Enums\StoreStaffRole;
use App\Support\SignupGuard;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::registration());
});

/**
 * The register form as a person sends it: the hidden fields as the page set them, opened 10 seconds ago.
 *
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function signupForm(array $overrides = []): array
{
    return [
        'name' => 'John Doe',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        SignupGuard::HONEYPOT => '',
        SignupGuard::STARTED => Crypt::encryptString((string) now()->subSeconds(10)->getTimestamp()),
        ...$overrides,
    ];
}

test('registration screen can be rendered with the hidden bot checks', function () {
    $this->get(route('register'))
        ->assertOk()
        ->assertSee('name="'.SignupGuard::HONEYPOT.'"', false)
        ->assertSee('name="'.SignupGuard::STARTED.'"', false);
});

test('new users can register', function () {
    $this->post(route('register.store'), signupForm())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticated();
});

test('bots are refused: hidden field filled, form sent in under 3 seconds, reused for hours, or sent without the form', function (Closure $form) {
    $this->post(route('register.store'), signupForm($form()))->assertSessionHasErrors('email');

    $this->assertGuest();
    expect(User::count())->toBe(0);
})->with([
    'hidden field filled' => [fn () => [SignupGuard::HONEYPOT => 'https://spam.example']],
    'too fast' => [fn () => [SignupGuard::STARTED => Crypt::encryptString((string) now()->getTimestamp())]],
    'stale form' => [fn () => [SignupGuard::STARTED => Crypt::encryptString((string) now()->subHours(3)->getTimestamp())]],
    'no start time' => [fn () => [SignupGuard::STARTED => '']],
    'forged start time' => [fn () => [SignupGuard::STARTED => (string) now()->subMinute()->getTimestamp()]],
]);

test('random-looking names and dot-stuffed Gmail addresses are refused', function () {
    $this->post(route('register.store'), signupForm(['name' => 'OQUELGLcuayzjweelUeM']))->assertSessionHasErrors('name');
    $this->post(route('register.store'), signupForm(['name' => 'PZbOWYsPcHjNveZWzmw']))->assertSessionHasErrors('name');
    $this->post(route('register.store'), signupForm(['email' => 'p.a.cer.s8.7@gmail.com']))->assertSessionHasErrors('email');

    expect(User::count())->toBe(0);
});

test('real names in any style still work', function (string $name) {
    expect(SignupGuard::looksRandom($name))->toBeFalse();
})->with(['Pradeep Karn', 'Aarav', 'MacDonald', 'Mary-Jane O\'Brien', 'प्रदीप कर्ण', 'Origin Items', 'Sriramakrishnan', 'Giftkidukan', 'JOHN DOE']);

test('a Gmail address that is the same inbox as an existing account is refused', function () {
    User::factory()->create(['email' => 'pacers87@gmail.com']);

    $this->post(route('register.store'), signupForm(['email' => 'pacers.87+shop@gmail.com']))->assertSessionHasErrors('email');
    expect(SignupGuard::canonicalGmail('P.Acers.87+x@GoogleMail.com'))->toBe('pacers87@gmail.com');
});

test('only 3 accounts an hour can be made from one connection', function () {
    RateLimiter::clear('signup:hour:127.0.0.1');
    RateLimiter::clear('signup:day:127.0.0.1');

    foreach (['ana@example.com', 'ben@example.com', 'cara@example.com'] as $email) {
        $this->post(route('register.store'), signupForm(['email' => $email]))->assertSessionHasNoErrors();
        auth()->logout();
    }

    $this->post(route('register.store'), signupForm(['email' => 'dev@example.com']))->assertSessionHasErrors('email');
    expect(User::count())->toBe(3);
});

test('never-used, never-verified accounts older than a week are removed daily; real ones stay', function () {
    $spam = User::factory()->unverified()->create(['created_at' => now()->subDays(8)]);
    $recent = User::factory()->unverified()->create(['created_at' => now()->subDays(2)]);
    $verified = User::factory()->create(['created_at' => now()->subDays(30)]);
    $phoneUser = User::factory()->unverified()->create(['created_at' => now()->subDays(30), 'phone' => '9876543210', 'phone_verified_at' => now()->subDays(30)]);

    // Added by an owner as a rider or picker, not signed in yet: kept
    $invitedRider = User::factory()->unverified()->create(['created_at' => now()->subDays(30), 'phone' => '9876543299']);
    Rider::create(['user_id' => $invitedRider->id, 'name' => 'Rider 3299', 'phone' => '9876543299', 'is_active' => true]);
    $invitedPicker = User::factory()->unverified()->create(['created_at' => now()->subDays(30), 'phone' => '9876543298']);
    testStore(SellerProfile::factory()->approved()->create()->id)->staff()->create(['user_id' => $invitedPicker->id, 'role' => StoreStaffRole::Picker]);

    $this->artisan('users:prune-unverified', ['--dry-run' => true])->expectsOutputToContain('1 account(s) would be removed')->assertSuccessful();

    $this->artisan('users:prune-unverified')->expectsOutputToContain('Removed 1')->assertSuccessful();

    expect(User::find($spam->id))->toBeNull()
        ->and(User::find($recent->id))->not->toBeNull()
        ->and(User::find($verified->id))->not->toBeNull()
        ->and(User::find($phoneUser->id))->not->toBeNull()
        ->and(User::find($invitedRider->id))->not->toBeNull()
        ->and(User::find($invitedPicker->id))->not->toBeNull();
});
