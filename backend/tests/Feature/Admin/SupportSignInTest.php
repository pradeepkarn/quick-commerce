<?php

use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// Support sign-in (docs/prompts/support-sign-in.md): a Super Admin signs in as an account on the support allow-list
// whose owner also allowed it (both needed), fully logged

function supportAdmin(bool $super = true): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $admin->assignRole($super ? 'Super Admin' : Role::findOrCreate('Helper '.uniqid(), 'admin'));

    return $admin->fresh();
}

test('nobody sees the support option until a Super Admin puts their account on the allow-list', function () {
    $user = User::factory()->create();
    SellerProfile::factory()->approved()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    $this->get(route('profile.edit'))->assertOk()->assertDontSee('data-test="support-access"', false);
    $this->get(route('seller.settings'))->assertOk()->assertDontSee('data-test="support-access"', false);
    Livewire::test('support-access')->assertDontSeeHtml('data-test="support-access-toggle"')->call('toggle')->assertForbidden();
    expect($user->fresh()->support_access_at)->toBeNull();

    $user->forceFill(['support_allowed_at' => now()])->save();
    $this->get(route('profile.edit'))->assertOk()->assertSee('data-test="support-access"', false);
    $this->get(route('seller.settings'))->assertOk()->assertSee('data-test="support-access"', false);
});

test('the person switches support access on and off themselves, and it is logged', function () {
    $user = User::factory()->create(['support_allowed_at' => now()]);
    $this->actingAs($user);

    Livewire::test('support-access')->assertSeeHtml('data-test="support-access-toggle"')->call('toggle');
    expect($user->fresh()->support_access_at)->not->toBeNull()
        ->and(AdminActivityLog::where('action', 'support_access.allowed')->count())->toBe(1);

    Livewire::test('support-access')->call('toggle');
    expect($user->fresh()->support_access_at)->toBeNull();
    $this->get(route('profile.edit'))->assertOk()->assertSee('data-test="support-access"', false);
});

test('a Super Admin signs in as a seller who allowed it, with full access, a red bar, and a logged start and end', function () {
    $seller = User::factory()->create(['support_allowed_at' => now(), 'support_access_at' => now()]);
    SellerProfile::factory()->approved()->create(['user_id' => $seller->id]);
    $admin = supportAdmin();
    $this->actingAs($admin, 'admin');

    $this->get(route('admin.customers.show', $seller))->assertOk()->assertSee('data-test="support-sign-in-button"', false);
    $this->from(route('admin.customers.show', $seller))
        ->post(route('admin.support-session.start', ['type' => 'user', 'id' => $seller->id]), ['reason' => 'updating prices'])
        ->assertRedirect(route('seller.dashboard'));

    expect(Auth::guard('web')->id())->toBe($seller->id)->and(Auth::guard('admin')->id())->toBe($admin->id);
    $started = AdminActivityLog::where('action', 'support_session.started')->sole();
    expect($started->admin_id)->toBe($admin->id)->and($started->properties['reason'])->toBe('updating prices')
        ->and($seller->fresh()->last_support_signin_at)->not->toBeNull();

    // The bar is on every page; a change made is logged as the admin acting for the seller
    $this->get(route('seller.dashboard'))->assertOk()->assertSee('data-test="support-session-bar"', false);
    Route::middleware('web')->post('support-test-action', fn () => 'ok');
    $this->post('/support-test-action')->assertOk();
    expect(AdminActivityLog::where('action', 'support_session.action')->sole()->properties['page'])->toBe('/support-test-action');

    // End session: back to the admin page, still signed in as admin, not as the seller
    $this->post(route('support-session.end'))->assertRedirect(route('admin.customers.show', $seller));
    expect(Auth::guard('web')->check())->toBeFalse()->and(Auth::guard('admin')->id())->toBe($admin->id)
        ->and(AdminActivityLog::where('action', 'support_session.ended')->sole()->properties['how'])->toBe('ended by the admin');
});

test('not on the allow-list, no consent, or not a Super Admin: no sign-in', function () {
    $user = User::factory()->create(['support_access_at' => now()]);
    // Consent alone is not enough: no button, and the address refuses
    $this->actingAs(supportAdmin(), 'admin')->get(route('admin.customers.show', $user))->assertOk()
        ->assertSee('data-test="support-allow-toggle"', false)->assertDontSee('data-test="support-sign-in-button"', false);
    $this->post(route('admin.support-session.start', ['type' => 'user', 'id' => $user->id]))->assertSessionHas('support_session_error');
    expect(Auth::guard('web')->check())->toBeFalse();

    // On the list but no consent: refused too
    $user->forceFill(['support_allowed_at' => now(), 'support_access_at' => null])->save();
    $this->actingAs(supportAdmin(), 'admin')
        ->from(route('admin.customers.show', $user))
        ->post(route('admin.support-session.start', ['type' => 'user', 'id' => $user->id]))
        ->assertRedirect(route('admin.customers.show', $user))->assertSessionHas('support_session_error');
    expect(Auth::guard('web')->check())->toBeFalse();

    $user->forceFill(['support_access_at' => now()])->save();
    $this->actingAs(supportAdmin(false), 'admin')->post(route('admin.support-session.allow', ['type' => 'user', 'id' => $user->id]), ['allowed' => 0])->assertForbidden();
    $this->actingAs(supportAdmin(false), 'admin')
        ->post(route('admin.support-session.start', ['type' => 'user', 'id' => $user->id]))->assertForbidden();
});

test('the session ends by itself when consent is switched off or it is not used for 2 hours', function () {
    $user = User::factory()->create(['support_allowed_at' => now(), 'support_access_at' => now()]);
    $admin = supportAdmin();
    $this->actingAs($admin, 'admin')->post(route('admin.support-session.start', ['type' => 'user', 'id' => $user->id]));
    expect(Auth::guard('web')->id())->toBe($user->id);

    $user->forceFill(['support_access_at' => null])->save();
    $this->get(route('home'))->assertOk()->assertDontSee('data-test="support-session-bar"', false);
    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(AdminActivityLog::where('action', 'support_session.ended')->sole()->properties['how'])->toBe('consent switched off');

    $user->forceFill(['support_access_at' => now()])->save();
    $this->post(route('admin.support-session.start', ['type' => 'user', 'id' => $user->id]));
    $this->travel(121)->minutes();
    $this->get(route('home'));
    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(AdminActivityLog::where('action', 'support_session.ended')->latest('id')->first()->properties['how'])->toBe('not used for 120 minutes');
});

test('a Super Admin puts an account on the allow-list and takes it off, which ends an open session', function () {
    $user = User::factory()->create(['support_access_at' => now()]);
    $admin = supportAdmin();
    $this->actingAs($admin, 'admin')->post(route('admin.support-session.allow', ['type' => 'user', 'id' => $user->id]), ['allowed' => 1]);
    expect($user->fresh()->support_allowed_at)->not->toBeNull()->and($user->fresh()->support_allowed_by_admin_id)->toBe($admin->id)
        ->and(AdminActivityLog::where('action', 'support_access.listed')->count())->toBe(1);

    $this->post(route('admin.support-session.start', ['type' => 'user', 'id' => $user->id]));
    expect(Auth::guard('web')->id())->toBe($user->id);
    $user->forceFill(['support_allowed_at' => null])->save();
    $this->get(route('home'));
    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(AdminActivityLog::where('action', 'support_session.ended')->sole()->properties['how'])->toBe('taken off the support allow-list');

    // Consent stays on: once listed again, the Super Admin can sign in again and again
    $this->post(route('admin.support-session.allow', ['type' => 'user', 'id' => $user->id]), ['allowed' => 1]);
    $this->post(route('admin.support-session.start', ['type' => 'user', 'id' => $user->id]));
    $this->post(route('support-session.end'));
    $this->post(route('admin.support-session.start', ['type' => 'user', 'id' => $user->id]));
    expect(Auth::guard('web')->id())->toBe($user->id)->and($user->fresh()->support_access_at)->not->toBeNull();
});
