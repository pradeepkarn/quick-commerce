<?php

use App\Mail\NewsletterConfirmMail;
use App\Marketing\BrevoClient;
use App\Marketing\Jobs\SyncMarketingContact;
use App\Marketing\MarketingConsents;
use App\Marketing\Models\MarketingConsent;
use App\Marketing\Models\MarketingContact;
use App\Marketing\Models\MarketingSetting;
use App\Marketing\Models\NewsletterSubscriber;
use App\Models\Admin;
use App\Models\User;
use App\Orders\Events\OrderPlaced;
use App\Support\AdminPermissions;
use App\Support\SignupGuard;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

function marketingOn(): void
{
    config(['services.brevo.api_key' => 'test-key', 'services.brevo.webhook_secret' => 'hook-secret-123']);
    MarketingSetting::query()->delete();
    MarketingSetting::create(['enabled' => true, 'customers_list_id' => 7, 'newsletter_list_id' => 8]);
}

function marketingAdmin(array $permissions): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create();
    $role = Role::create(['name' => 'Role_'.uniqid(), 'guard_name' => 'admin']);
    $role->syncPermissions($permissions);
    $admin->assignRole($role);

    return $admin;
}

// --- Asking ---

test('sign-up records "email me offers" only when ticked', function (bool $ticked) {
    Queue::fake();
    $form = [
        'name' => 'Asha Rao', 'email' => 'asha@example.com', 'password' => 'password', 'password_confirmation' => 'password',
        SignupGuard::HONEYPOT => '', SignupGuard::STARTED => Crypt::encryptString((string) now()->subSeconds(10)->getTimestamp()),
    ] + ($ticked ? ['marketing_email' => '1'] : []);

    $this->post(route('register.store'), $form)->assertSessionHasNoErrors();

    $user = User::where('email', 'asha@example.com')->firstOrFail();
    expect($user->marketing_email)->toBe($ticked)
        ->and($user->marketing_email_at !== null)->toBe($ticked)
        ->and(MarketingConsent::where('email', 'asha@example.com')->where('action', 'opt_in')->where('source', 'signup')->exists())->toBe($ticked);
    $ticked ? Queue::assertPushed(SyncMarketingContact::class) : Queue::assertNotPushed(SyncMarketingContact::class);
})->with(['ticked' => [true], 'unticked' => [false]]);

test('the register page shows the box unticked', function () {
    $this->get(route('register'))->assertOk()
        ->assertSee('data-test="register-marketing-email"', false)
        ->assertDontSee('name="marketing_email" value="1" checked', false);
});

test('the settings switch turns offers on and off and logs both', function () {
    Queue::fake();
    $user = User::factory()->create(['email' => 'ravi@example.com']);

    Livewire::actingAs($user)->test('pages::settings.profile')
        ->assertSeeHtml('data-test="settings-marketing-email"')
        ->set('marketingEmail', true);
    expect($user->fresh()->marketing_email)->toBeTrue();

    Livewire::actingAs($user->fresh())->test('pages::settings.profile')->set('marketingEmail', false);
    expect($user->fresh()->marketing_email)->toBeFalse()
        ->and(MarketingConsent::where('email', 'ravi@example.com')->pluck('action')->all())->toBe(['opt_in', 'opt_out']);
});

test('a customer without an email cannot switch offers on', function () {
    $user = User::factory()->create(['email' => null, 'phone' => '9876500000', 'phone_verified_at' => now()]);

    Livewire::actingAs($user)->test('pages::settings.profile')->set('marketingEmail', true)->assertSet('marketingEmail', false);
    expect($user->fresh()->marketing_email)->toBeFalse();
});

test('checkout asks only customers with an email who never answered', function () {
    $consents = app(MarketingConsents::class);
    $asked = fn (User $u) => $u->fresh()->marketing_email_at === null && filled($u->email);

    $user = User::factory()->create();
    expect($asked($user))->toBeTrue();
    $consents->setForUser($user, false, 'checkout');
    expect($asked($user))->toBeFalse()
        ->and(MarketingConsent::where('email', mb_strtolower($user->email))->value('action'))->toBe('opt_out')
        ->and(MarketingContact::count())->toBe(0); // a first "no" sends nothing anywhere
});

// --- Footer sign-up (double opt-in) ---

test('the footer form sends a confirm link and adds nobody until it is clicked', function () {
    Mail::fake();
    Queue::fake();

    $this->post(route('newsletter.subscribe'), ['email' => 'Visitor@Example.com'])->assertRedirect()->assertSessionHas('newsletter_status');

    $sub = NewsletterSubscriber::where('email', 'visitor@example.com')->firstOrFail();
    expect($sub->status)->toBe('pending');
    Mail::assertQueued(NewsletterConfirmMail::class);
    Queue::assertNotPushed(SyncMarketingContact::class);

    $this->get(route('newsletter.confirm', $sub->fresh()->confirm_token))->assertOk()->assertSee('subscribed');
    expect($sub->fresh()->status)->toBe('subscribed')
        ->and(app(MarketingConsents::class)->wantsEmail('visitor@example.com'))->toBeTrue();
    Queue::assertPushed(SyncMarketingContact::class, fn ($job) => $job->email === 'visitor@example.com');

    // The link only works once
    $this->get(route('newsletter.confirm', 'unknown-token'))->assertOk()->assertSee('expired');
});

test('the footer form ignores bots and says the same for known addresses', function () {
    Mail::fake();
    $this->post(route('newsletter.subscribe'), ['email' => 'bot@example.com', 'website' => 'http://spam'])->assertSessionHas('newsletter_status');
    expect(NewsletterSubscriber::count())->toBe(0);

    NewsletterSubscriber::create(['email' => 'known@example.com', 'status' => 'subscribed']);
    $this->post(route('newsletter.subscribe'), ['email' => 'known@example.com'])->assertSessionHas('newsletter_status');
    Mail::assertNothingQueued();

    $this->post(route('newsletter.subscribe'), ['email' => 'not-an-email'])->assertSessionHasErrorsIn('newsletter', 'email');
});

test('confirming the footer link also opts in the account with that email', function () {
    Mail::fake();
    Queue::fake();
    $user = User::factory()->create(['email' => 'meera@example.com']);
    app(MarketingConsents::class)->requestNewsletter('meera@example.com');
    $token = NewsletterSubscriber::where('email', 'meera@example.com')->value('confirm_token');

    expect($user->fresh()->marketing_email)->toBeFalse(); // typing someone's email changes nothing
    app(MarketingConsents::class)->confirmNewsletter($token);
    expect($user->fresh()->marketing_email)->toBeTrue();
});

// --- Sending to Brevo ---

test('an opted-in customer is sent to the customers list with their details', function () {
    marketingOn();
    Http::fake(['*/contacts' => Http::response([], 201)]);
    $user = User::factory()->create(['name' => 'Asha Rao', 'email' => 'asha@example.com', 'marketing_email' => true, 'marketing_email_at' => now()]);

    (new SyncMarketingContact('asha@example.com'))->handle(app(BrevoClient::class), app(MarketingConsents::class));

    Http::assertSent(function (HttpRequest $request) {
        return $request->method() === 'POST' && str_ends_with($request->url(), '/contacts')
            && $request->header('api-key')[0] === 'test-key'
            && $request['email'] === 'asha@example.com'
            && $request['listIds'] === [7]
            && ((array) $request['attributes'])['FIRSTNAME'] === 'Asha'
            && ((array) $request['attributes'])['ORDERS_COUNT'] === 0;
    });
    expect(MarketingContact::where('email', 'asha@example.com')->value('status'))->toBe('synced');
});

test('nobody who did not agree is ever sent to Brevo', function () {
    marketingOn();
    Http::fake();
    User::factory()->create(['email' => 'no@example.com', 'marketing_email' => false]);

    (new SyncMarketingContact('no@example.com'))->handle(app(BrevoClient::class), app(MarketingConsents::class));

    Http::assertNothingSent();
    expect(MarketingContact::where('email', 'no@example.com')->value('status'))->toBe('unsubscribed');
});

test('opting out after being synced unsubscribes the contact in Brevo', function () {
    marketingOn();
    Http::fake(['*' => Http::response([], 204)]);
    User::factory()->create(['email' => 'out@example.com', 'marketing_email' => false]);
    MarketingContact::create(['email' => 'out@example.com', 'status' => 'synced', 'synced_at' => now()]);

    (new SyncMarketingContact('out@example.com'))->handle(app(BrevoClient::class), app(MarketingConsents::class));

    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && str_contains($r->url(), 'contacts/out%40example.com') && $r['emailBlacklisted'] === true);
});

test('nothing is sent while the sync is off, and Brevo errors are recorded and retried', function () {
    Http::fake(['*' => Http::response(['message' => 'Key not found'], 401)]);
    config(['services.brevo.api_key' => 'test-key']);
    User::factory()->create(['email' => 'wait@example.com', 'marketing_email' => true]);

    (new SyncMarketingContact('wait@example.com'))->handle(app(BrevoClient::class), app(MarketingConsents::class));
    Http::assertNothingSent();

    marketingOn();
    expect(fn () => (new SyncMarketingContact('wait@example.com'))->handle(app(BrevoClient::class), app(MarketingConsents::class)))
        ->toThrow(RuntimeException::class, 'Key not found');
    $contact = MarketingContact::where('email', 'wait@example.com')->first();
    expect($contact->status)->toBe('failed')->and($contact->attempts)->toBe(1)->and($contact->last_error)->not->toContain('test-key');
});

test('placing an order refreshes an opted-in customer only', function () {
    Queue::fake();
    $in = User::factory()->create(['marketing_email' => true]);
    $out = User::factory()->create();

    event(new OrderPlaced('01ORDER', $in->id, []));
    event(new OrderPlaced('01ORDER2', $out->id, []));

    Queue::assertPushed(SyncMarketingContact::class, 1);
});

// --- Unsubscribe webhook ---

test('the Brevo webhook needs the secret and turns offers off', function () {
    marketingOn();
    Http::fake();
    $user = User::factory()->create(['email' => 'stop@example.com', 'marketing_email' => true, 'marketing_email_at' => now()]);

    $this->postJson('/webhooks/brevo/wrong-secret', ['event' => 'unsubscribed', 'email' => 'stop@example.com'])->assertNotFound();
    expect($user->fresh()->marketing_email)->toBeTrue();

    $this->postJson('/webhooks/brevo/hook-secret-123', ['event' => 'unsubscribed', 'email' => 'stop@example.com'])->assertOk();
    expect($user->fresh()->marketing_email)->toBeFalse()
        ->and(MarketingConsent::where('email', 'stop@example.com')->where('action', 'opt_out')->value('source'))->toBe('brevo')
        ->and(MarketingContact::where('email', 'stop@example.com')->value('status'))->toBe('unsubscribed');
    Http::assertNothingSent();
});

// --- Admin ---

test('admin email marketing page: view, manage and the switch', function () {
    $viewer = marketingAdmin([AdminPermissions::MARKETING_VIEW]);
    $this->actingAs($viewer, 'admin')->get(route('admin.marketing.email'))->assertOk()->assertSee('Email marketing');
    Livewire::actingAs($viewer, 'admin')->test('pages::admin.marketing.email')->call('save')->assertForbidden();

    $manager = marketingAdmin([AdminPermissions::MARKETING_VIEW, AdminPermissions::MARKETING_MANAGE]);
    config(['services.brevo.api_key' => null]);
    Livewire::actingAs($manager, 'admin')->test('pages::admin.marketing.email')
        ->set('customersListId', 3)->set('newsletterListId', 4)->set('enabled', true)
        ->call('save')->assertHasErrors('enabled');

    Queue::fake();
    config(['services.brevo.api_key' => 'test-key']);
    User::factory()->create(['email' => 'early@example.com', 'marketing_email' => true]);
    Livewire::actingAs($manager, 'admin')->test('pages::admin.marketing.email')
        ->set('customersListId', 3)->set('newsletterListId', 4)->set('enabled', true)
        ->call('save')->assertHasNoErrors();
    expect(MarketingSetting::current()->isActive())->toBeTrue();
    // Switching on sends those who agreed earlier
    Queue::assertPushed(SyncMarketingContact::class, fn ($job) => $job->email === 'early@example.com');

    $this->actingAs(marketingAdmin([AdminPermissions::ORDERS_VIEW]), 'admin')->get(route('admin.marketing.email'))->assertForbidden();
});
