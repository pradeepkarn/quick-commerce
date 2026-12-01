<?php

use App\Fees\Models\FeeSchedule;
use App\Helpdesk\Enums\TicketCategory;
use App\Helpdesk\Services\HelpdeskService;
use App\Models\Admin;
use App\Models\Category;
use App\Models\SellerDocument;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Shared\Enums\FeeScheduleStatus;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    // Ensure permissions exist for the admin guard
    Artisan::call('permissions:sync');
});

function getRouteParam(string $routeName): array
{
    return match ($routeName) {
        'admin.support.show' => [
            'ticket' => app(HelpdeskService::class)->openCustomerTicket(
                user: User::factory()->create(),
                category: TicketCategory::Other,
                subject: 'RBAC check ticket',
                body: 'Checking the support route permissions.',
            )->ticket_number,
        ],
        'admin.customers.show' => [
            'user' => User::factory()->create(),
        ],
        'admin.sellers.show' => [
            'sellerProfile' => SellerProfile::factory()->create(),
        ],
        'admin.sellers.documents.show' => [
            'document' => (function () {
                Storage::disk('local')->put('kyc-documents/test.pdf', 'dummy content');
                $profile = SellerProfile::factory()->create();

                return SellerDocument::create([
                    'seller_profile_id' => $profile->id,
                    'type' => 'pan_card',
                    'path' => 'kyc-documents/test.pdf',
                    'original_name' => 'test.pdf',
                ]);
            })(),
        ],
        'admin.catalog.vertical-attributes' => [
            'vertical' => (function () {
                $category = Category::create(['name' => 'Toys']);

                return Vertical::create([
                    'category_id' => $category->id,
                    'name' => 'Action Figures',
                    'hsn_code' => '9503',
                    'gst_rate' => 18.0,
                ]);
            })(),
        ],
        'admin.fees.show' => [
            'feeSchedule' => (function () {
                return FeeSchedule::create([
                    'name' => 'Route Param Sched',
                    'version' => 1,
                    'status' => FeeScheduleStatus::Active,
                    'effective_from' => now()->subDay(),
                    'gst_rate' => 18.00,
                    'tcs_rate' => 0.50,
                    'tds_standard_rate' => 0.10,
                    'tds_no_pan_rate' => 5.00,
                    'default_weight_grams' => 500,
                ]);
            })(),
        ],
        'admin.fees.edit' => [
            'feeSchedule' => (function () {
                return FeeSchedule::create([
                    'name' => 'Draft Route Param Sched',
                    'version' => 1,
                    'status' => FeeScheduleStatus::Draft,
                    'gst_rate' => 18.00,
                    'tcs_rate' => 0.50,
                    'tds_standard_rate' => 0.10,
                    'tds_no_pan_rate' => 5.00,
                    'default_weight_grams' => 500,
                ]);
            })(),
        ],
        default => [],
    };
}

dataset('admin_protected_routes', [
    ['admin.customers', AdminPermissions::CUSTOMERS_VIEW],
    ['admin.customers.show', AdminPermissions::CUSTOMERS_VIEW],
    ['admin.sellers.index', AdminPermissions::SELLERS_VIEW],
    ['admin.sellers.show', AdminPermissions::SELLERS_VIEW],
    ['admin.sellers.documents.show', AdminPermissions::SELLERS_KYC],
    ['admin.catalog.categories', AdminPermissions::CATALOG_CATEGORIES],
    ['admin.catalog.verticals', AdminPermissions::CATALOG_VERTICALS],
    ['admin.catalog.vertical-attributes', AdminPermissions::CATALOG_ATTRIBUTES],
    ['admin.catalog.brands', AdminPermissions::CATALOG_BRANDS_MANAGE],
    ['admin.catalog.products', AdminPermissions::CATALOG_PRODUCTS_VIEW],
    ['admin.fees.index', AdminPermissions::FEES_VIEW],
    ['admin.fees.show', AdminPermissions::FEES_VIEW],
    ['admin.fees.create', AdminPermissions::FEES_MANAGE],
    ['admin.fees.edit', AdminPermissions::FEES_MANAGE],
    ['admin.settlements.index', AdminPermissions::SETTLEMENTS_VIEW],
    ['admin.settlements.reports', AdminPermissions::SETTLEMENTS_VIEW],
    ['admin.payouts.index', AdminPermissions::PAYOUTS_VIEW],
    ['admin.staff', AdminPermissions::ADMINS_VIEW],
    ['admin.roles', AdminPermissions::ROLES_MANAGE],
    ['admin.activity-logs', AdminPermissions::AUDIT_VIEW],
    ['admin.refunds.index', AdminPermissions::RETURNS_VIEW],
    ['admin.settings.branding', AdminPermissions::BRANDING_VIEW],
    ['admin.support.index', AdminPermissions::SUPPORT_VIEW],
    ['admin.support.show', AdminPermissions::SUPPORT_VIEW],
    ['admin.support.settings', AdminPermissions::SUPPORT_SETTINGS],
    ['admin.payments.settings', AdminPermissions::PAYMENTS_MANAGE],
    ['admin.payments.index', AdminPermissions::PAYMENTS_VIEW],
    ['admin.support.report', AdminPermissions::SUPPORT_VIEW],
]);

test('admin route returns 403 when staff lacks required permission and 200 when granted', function (string $routeName, string $permission) {
    $params = getRouteParam($routeName);
    $url = route($routeName, $params);

    // 1. Staff without the permission -> 403
    $staff = Admin::factory()->create();
    $roleWithoutPerm = Role::findOrCreate('Test Role Without Perm', 'admin');
    $staff->assignRole($roleWithoutPerm);

    $response = $this->actingAs($staff, 'admin')->get($url);
    $response->assertForbidden();

    // 2. Staff with the permission -> 200
    $roleWithPerm = Role::findOrCreate('Test Role With Perm', 'admin');
    $roleWithPerm->givePermissionTo($permission);
    $staff->assignRole($roleWithPerm);

    $allowedResponse = $this->actingAs($staff->fresh(), 'admin')->get($url);
    $allowedResponse->assertOk();
})->with('admin_protected_routes');

test('web customer or seller cannot pass any admin permission check and is redirected to admin login', function (string $routeName) {
    $params = getRouteParam($routeName);
    $url = route($routeName, $params);

    $customer = User::factory()->create();

    // Even if a web user somehow had a permission assigned in web guard
    $response = $this->actingAs($customer, 'web')->get($url);
    $response->assertRedirect(route('admin.login'));
})->with('admin_protected_routes');

test('guest is redirected to admin login for all protected routes', function (string $routeName) {
    $params = getRouteParam($routeName);
    $url = route($routeName, $params);

    $this->get($url)->assertRedirect(route('admin.login'));
})->with('admin_protected_routes');
