<?php

use App\Helpdesk\Services\GrievanceOfficerService;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Artisan::call('permissions:sync');
});

function grievanceAdmin(array $permissions): Admin
{
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('Grievance '.uniqid(), 'admin');
    $role->givePermissionTo($permissions);
    $admin->assignRole($role);

    return $admin->fresh();
}

test('public grievance page says details are coming until configured', function () {
    $this->get(route('grievance-officer'))
        ->assertOk()
        ->assertSee('will be published here shortly')
        ->assertSee('48 hours')
        ->assertSee('one month');
});

test('admin with support.settings saves the grievance officer and the public page shows them', function () {
    $admin = grievanceAdmin([AdminPermissions::SUPPORT_SETTINGS]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.support-settings')
        ->set('grievance_name', 'Priya Nair')
        ->set('grievance_designation', 'Grievance Officer')
        ->set('grievance_email', 'grievance@example.com')
        ->set('grievance_phone', '+91 80 1234 5678')
        ->set('grievance_address', "2nd Floor, MG Road\nBengaluru 560001")
        ->call('save')
        ->assertHasNoErrors();

    expect(app(GrievanceOfficerService::class)->isConfigured())->toBeTrue()
        ->and(AdminActivityLog::query()->where('action', 'support.grievance_officer_updated')->exists())->toBeTrue();

    $this->get(route('grievance-officer'))
        ->assertOk()
        ->assertSee('Priya Nair')
        ->assertSee('grievance@example.com')
        ->assertSee('Bengaluru 560001');
});

test('grievance officer details are validated', function () {
    Livewire::actingAs(grievanceAdmin([AdminPermissions::SUPPORT_SETTINGS]), 'admin')
        ->test('pages::admin.support-settings')
        ->set('grievance_name', '')
        ->set('grievance_email', 'not-an-email')
        ->set('grievance_phone', 'call me')
        ->call('save')
        ->assertHasErrors(['grievance_name', 'grievance_designation', 'grievance_email', 'grievance_phone', 'grievance_address']);
});

test('settings page needs support.settings', function () {
    $this->actingAs(grievanceAdmin([AdminPermissions::SUPPORT_VIEW]), 'admin')
        ->get(route('admin.support.settings'))
        ->assertForbidden();
});

test('storefront footer links to the grievance officer', function () {
    $this->get(route('grievance-officer'))->assertSee(route('grievance-officer'), false);
});
