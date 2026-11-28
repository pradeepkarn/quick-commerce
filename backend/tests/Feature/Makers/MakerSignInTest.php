<?php

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerPinService;
use App\Makers\MakerService;
use App\Makers\MakersServiceProvider;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerLedgerEntry;
use App\Models\Admin;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// docs/prompts/artisan-makers.md, A4a: the maker's own page, signed in with mobile and PIN

function a4On(): void
{
    config(['makers.enabled' => true]);
    (new MakersServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();
}

function a4Admin(array $permissions): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('A4 '.uniqid(), 'admin');
    $role->givePermissionTo($permissions);
    $admin->assignRole($role);

    return $admin->fresh();
}

function a4Maker(string $status = Maker::ACTIVE, string $mobile = '9876501234'): Maker
{
    return Maker::forceCreate([
        'status' => $status, 'name' => 'Sita Devi', 'group_name' => 'Mithila Sikki Kala', 'mobile' => $mobile,
        'craft' => 'Sikki grass art', 'district' => 'Darbhanga', 'state' => 'Bihar', 'source' => 'admin',
        'tax_model' => 'unregistered_handmade', 'is_artisan' => true,
    ]);
}

/** A maker with a PIN they chose themselves */
function a4Ready(string $pin = '482915'): Maker
{
    $maker = a4Maker();
    $maker->forceFill(['pin_hash' => Hash::make($pin), 'pin_must_change' => false, 'pin_set_at' => now()->subDay()])->save();

    return $maker->fresh();
}

/** Signed in on the maker page as a real request would be: the site's default guard stays `web`. */
function a4SignIn($test, Maker $maker): void
{
    $test->actingAs($maker, 'maker')->withSession([EnsureMakerSignedIn::SESSION_PIN => $maker->pin_set_at?->getTimestamp()]);
    Auth::shouldUse('web');
}

beforeEach(function () {
    RateLimiter::clear('maker-login:127.0.0.1');
});

test('the maker pages are not there while the module is switched off', function () {
    config(['makers.enabled' => false]);

    $this->get('/maker/login')->assertNotFound();
    $this->get('/maker')->assertNotFound();
});

test('admin sets a PIN for an active maker, shown once and stored only as a hash', function () {
    a4On();
    $maker = a4Maker();
    $admin = a4Admin([AdminPermissions::MAKERS_VIEW, AdminPermissions::MAKERS_MANAGE]);

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.show', ['maker' => $maker])
        ->assertSee('No PIN yet')
        ->call('issuePin')
        ->assertSee('New PIN, shown only now');

    $maker->refresh();
    expect($maker->pin_hash)->not->toBeNull()
        ->and($maker->pin_must_change)->toBeTrue()
        ->and($maker->pin_set_by_admin_id)->toBe($admin->id);
    preg_match('/PIN: (\d{6})/', $page->html(), $m);
    expect($m[1] ?? null)->not->toBeNull()
        ->and(Hash::check($m[1], $maker->pin_hash))->toBeTrue()
        ->and($maker->pin_hash)->not->toContain($m[1]);

    // Someone who can only look cannot make PINs, and a lead gets none
    Livewire::actingAs(a4Admin([AdminPermissions::MAKERS_VIEW]), 'admin')
        ->test('pages::admin.makers.show', ['maker' => $maker])->call('issuePin')->assertForbidden();
    expect(fn () => app(MakerPinService::class)->issue(a4Maker(Maker::LEAD, '9876509999'), $admin->id))
        ->toThrow(DomainException::class, 'active');
});

test('a maker signs in with the PIN from admin, then must choose their own before anything else', function () {
    a4On();
    $maker = a4Maker();
    $pin = app(MakerPinService::class)->issue($maker, a4Admin([])->id);

    Livewire::test('pages::maker.login')
        ->set('mobile', '+91 98765 01234')->set('pin', $pin)
        ->call('signIn')
        ->assertHasNoErrors()
        ->assertRedirect(route('maker.pin'));
    expect(Auth::guard('maker')->id())->toBe($maker->id);

    // Every other page sends them to choose a PIN first
    $this->get(route('maker.home'))->assertRedirect(route('maker.pin'));

    Livewire::test('pages::maker.pin')->set('pin', '123456')->set('confirm', '123456')->call('save')->assertHasErrors('pin');
    Livewire::test('pages::maker.pin')->set('pin', '501234')->set('confirm', '501234')->call('save')->assertHasErrors('pin'); // end of their mobile
    Livewire::test('pages::maker.pin')->set('pin', '736184')->set('confirm', '736185')->call('save')->assertHasErrors('pin');
    Livewire::test('pages::maker.pin')->set('pin', '736184')->set('confirm', '736184')->call('save')->assertRedirect(route('maker.home'));

    $maker->refresh();
    expect($maker->pin_must_change)->toBeFalse()
        ->and(Hash::check('736184', $maker->pin_hash))->toBeTrue()
        ->and($maker->last_signed_in_at)->not->toBeNull();

    $this->get(route('maker.home'))->assertOk()->assertSee('Mithila Sikki Kala');
});

test('a wrong PIN, an unknown mobile and a maker who cannot sign in all get the same answer', function () {
    a4On();
    a4Ready('482915');
    a4Maker(Maker::LEAD, '9876507777')->forceFill(['pin_hash' => Hash::make('482915')])->save();

    session()->put('maker_lang', 'en');
    foreach ([['9876501234', '111999'], ['9000000000', '482915'], ['9876507777', '482915']] as [$mobile, $pin]) {
        Livewire::test('pages::maker.login')->set('mobile', $mobile)->set('pin', $pin)->call('signIn')
            ->assertHasErrors('pin')->assertSee('The mobile number or PIN is not right');
    }
    expect(Auth::guard('maker')->check())->toBeFalse();
});

test('five wrong PINs lock that mobile for 15 minutes, even with the right PIN', function () {
    a4On();
    $maker = a4Ready('482915');
    $pins = app(MakerPinService::class);

    foreach (range(1, 4) as $try) {
        expect($pins->attempt('9876501234', '000111')['error'])->toBe('wrong');
    }
    expect($pins->attempt('9876501234', '000111')['error'])->toBe('locked');
    expect($pins->attempt('9876501234', '482915'))->toMatchArray(['maker' => null, 'error' => 'locked']);

    $this->travel(16)->minutes();
    expect($pins->attempt('9876501234', '482915')['maker']?->id)->toBe($maker->id);
});

test('one phone gets at most 20 tries in 15 minutes, whatever mobile it types', function () {
    a4On();
    a4Ready('482915');

    foreach (range(1, 20) as $try) {
        Livewire::test('pages::maker.login')->set('mobile', '9'.str_pad((string) $try, 9, '0', STR_PAD_LEFT))->set('pin', '111999')->call('signIn');
    }
    Livewire::test('pages::maker.login')->set('mobile', '9876501234')->set('pin', '482915')->call('signIn')->assertHasErrors('pin');
    expect(Auth::guard('maker')->check())->toBeFalse();
});

test('a new PIN from admin signs out the phone already signed in', function () {
    a4On();
    $maker = a4Ready();
    a4SignIn($this, $maker);
    $this->get(route('maker.home'))->assertOk();

    $this->travel(1)->minutes();
    app(MakerPinService::class)->issue($maker, a4Admin([])->id);

    $this->get(route('maker.home'))->assertRedirect(route('maker.login'));
    expect(Auth::guard('maker')->check())->toBeFalse();
});

test('a maker who withdraws consent loses their PIN and is signed out', function () {
    a4On();
    $maker = a4Ready();
    a4SignIn($this, $maker);

    app(MakerService::class)->withdraw($maker, 'phone_call', null);

    expect($maker->fresh()->pin_hash)->toBeNull();
    $this->get(route('maker.home'))->assertRedirect(route('maker.login'));
});

test('the home page shows the maker\'s own money in Hindi by default, and switches to English', function () {
    a4On();
    $maker = a4Ready();
    MakerLedgerEntry::forceCreate(['maker_id' => $maker->id, 'type' => MakerLedgerEntry::PURCHASE, 'status' => MakerLedgerEntry::ON_HOLD, 'amount_paise' => 71514]);
    a4SignIn($this, $maker);

    $this->get(route('maker.home'))->assertOk()->assertSee('मिलना है')->assertSee('+ ₹715.14 रुका हुआ', false);

    $this->post(route('maker.language', 'en'))->assertRedirect();
    expect($maker->fresh()->language)->toBe('en');
    $this->get(route('maker.home'))->assertOk()->assertSee('To be paid')->assertSee('+ ₹715.14 on hold', false);
    $this->get(route('maker.me'))->assertOk()->assertSee('Change PIN');

    $this->post(route('maker.logout'))->assertRedirect(route('maker.login'));
    $this->get(route('maker.home'))->assertRedirect(route('maker.login'));
});

test('signing out of the maker page leaves an admin signed in on the same browser', function () {
    a4On();
    $maker = a4Ready();
    $admin = a4Admin([AdminPermissions::MAKERS_VIEW]);
    $this->actingAs($admin, 'admin');
    a4SignIn($this, $maker);

    $this->post(route('maker.logout'));

    expect(Auth::guard('admin')->check())->toBeTrue()->and(Auth::guard('maker')->check())->toBeFalse();
});

test('a page left open cannot change the PIN after admin gave a new one', function () {
    a4On();
    $maker = a4Ready();
    a4SignIn($this, $maker);
    session()->put(EnsureMakerSignedIn::SESSION_PIN, $maker->pin_set_at?->getTimestamp());
    Auth::guard('maker')->setUser($maker);

    $this->travel(1)->minutes();
    app(MakerPinService::class)->issue($maker, a4Admin([])->id);

    Livewire::test('pages::maker.pin')->set('pin', '736184')->set('confirm', '736184')->call('save')->assertForbidden();
    expect($maker->fresh()->pin_must_change)->toBeTrue();
});
