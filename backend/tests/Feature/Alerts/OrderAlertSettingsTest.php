<?php

use App\Alerts\Models\OrderAlertSetting;
use App\Models\Admin;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// docs/prompts/order-alerts.md, R3: the order alerts card in Admin → Settings → Email

function alertsAdmin(array $permissions): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('Alerts '.uniqid(), 'admin');
    $role->givePermissionTo($permissions);
    $admin->assignRole($role);

    return $admin->fresh();
}

test('admin sets who gets order alerts and which kinds, and can change them later', function () {
    $page = Livewire::actingAs(alertsAdmin([AdminPermissions::BRANDING_VIEW, AdminPermissions::BRANDING_MANAGE]), 'admin')
        ->test('pages::admin.settings.email')
        ->assertSeeHtml('data-test="order-alerts"')
        ->set('alertRecipients', 'Owner@Example.com, second@example.com owner@example.com')
        ->set('alertKinds', ['new_order', 'refund'])
        ->call('saveAlerts')
        ->assertHasNoErrors()
        ->assertSee('Order alerts go to owner@example.com, second@example.com');

    expect(OrderAlertSetting::sole())
        ->recipients->toBe(['owner@example.com', 'second@example.com'])
        ->kinds->toBe(['new_order', 'refund']);

    $page->set('alertRecipients', 'new@example.com')->call('saveAlerts');
    expect(OrderAlertSetting::sole()->recipients)->toBe(['new@example.com']);
});

test('a wrong address or too many are refused', function () {
    $page = Livewire::actingAs(alertsAdmin([AdminPermissions::BRANDING_VIEW, AdminPermissions::BRANDING_MANAGE]), 'admin')
        ->test('pages::admin.settings.email');

    $page->set('alertRecipients', 'owner@example.com, not-an-email')->call('saveAlerts')->assertHasErrors('alertRecipients');
    $page->set('alertRecipients', 'a@x.com b@x.com c@x.com d@x.com e@x.com f@x.com')->call('saveAlerts')->assertHasErrors('alertRecipients');

    expect(OrderAlertSetting::count())->toBe(0);
});

test('only admins who manage branding can change order alerts', function () {
    Livewire::actingAs(alertsAdmin([AdminPermissions::BRANDING_VIEW]), 'admin')
        ->test('pages::admin.settings.email')
        ->set('alertRecipients', 'owner@example.com')
        ->call('saveAlerts')
        ->assertForbidden();
});
