<?php

use App\Mail\SellerBusinessDetailsChangedMail;
use App\Models\Admin;
use App\Models\SellerProfile;
use App\Models\User;
use App\Orders\Data\SellerSnapshot;
use App\Orders\Enums\OrderStatus;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\PaymentStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\Order;
use App\Orders\Models\SellerOrder;
use App\Sellers\Contracts\SellerPayoutLookupInterface;
use App\Sellers\Models\SellerProfileChange;
use App\Sellers\Services\SellerBusinessDetailsService;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Mail::fake();
});

function bizSeller(array $attributes = []): SellerProfile
{
    $user = User::factory()->create(['email' => 'asha@example.com']);

    return SellerProfile::factory()->approved()->create([
        'user_id' => $user->id,
        'legal_name' => 'Asha Toys LLP',
        'business_type' => 'individual',
        'pan' => 'ABCDE1234F',
        'gstin' => '27ABCDE1234F1Z5',
        'bank_account_holder' => 'Asha Verma',
        'bank_account_number' => '111122223333',
        'ifsc' => 'HDFC0001111',
        'pickup_address_line1' => '12 Market Road',
        'pickup_address_line2' => null,
        'pickup_city' => 'Pune',
        'pickup_state' => 'Maharashtra',
        'pickup_postal_code' => '411001',
        'bank_updated_at' => null,
        'reviewed_at' => now()->subMonth(),
        ...$attributes,
    ]);
}

function bizAdmin(array $permissions): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create();
    $role = Role::create(['name' => 'Role_'.uniqid(), 'guard_name' => 'admin']);
    $role->syncPermissions($permissions);
    $admin->assignRole($role);

    return $admin;
}

test('admin unlocks business details; the seller changes them once and they lock again, with history and an email', function () {
    $seller = bizSeller();
    $admin = bizAdmin([AdminPermissions::SELLERS_VIEW, AdminPermissions::SELLERS_MANAGE, AdminPermissions::SELLERS_KYC]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.sellers-show', ['sellerProfile' => $seller])
        ->assertSee('Locked')
        ->set('detailsEditDays', '3')
        ->call('allowDetailsEdit')
        ->assertHasNoErrors();

    $seller->refresh();
    expect($seller->canEditBusinessDetails())->toBeTrue()
        ->and($seller->details_edit_allowed_by)->toBe($admin->id);

    Livewire::actingAs($seller->user)
        ->test('pages::seller.profile')
        ->assertSeeHtml('data-test="business-unlocked"')
        ->assertSet('biz.bank_account_number', '')
        ->set('biz.legal_name', 'Asha Toys Pvt Ltd')
        ->set('biz.business_type', 'company')
        ->set('biz.bank_account_number', '999988887777')
        ->set('biz.bank_account_number_confirmation', '999988887777')
        ->set('biz.ifsc', 'sbin0002222')
        ->set('biz.pickup_address_line1', '7 Warehouse Lane')
        ->call('saveBusinessDetails')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="business-locked"');

    $seller->refresh();
    expect($seller->legal_name)->toBe('Asha Toys Pvt Ltd')
        ->and($seller->business_type)->toBe('company')
        ->and($seller->bank_account_number)->toBe('999988887777')
        ->and($seller->ifsc)->toBe('SBIN0002222')
        ->and($seller->pickup_address_line1)->toBe('7 Warehouse Lane')
        ->and($seller->user->email)->toBe('asha@example.com')
        ->and($seller->canEditBusinessDetails())->toBeFalse()
        ->and($seller->bank_updated_at)->not->toBeNull()
        ->and($seller->isBankVerified())->toBeFalse();

    $changes = SellerProfileChange::where('seller_profile_id', $seller->id)->pluck('new_value', 'field');
    expect($changes->keys()->sort()->values()->all())->toBe(['bank_account_number', 'business_type', 'ifsc', 'legal_name', 'pickup_address_line1'])
        ->and($changes['bank_account_number'])->toBe('••••••••7777')
        ->and(SellerProfileChange::where('field', 'legal_name')->value('allowed_by_admin_id'))->toBe($admin->id);

    Mail::assertQueued(SellerBusinessDetailsChangedMail::class, fn ($m) => $m->hasTo('asha@example.com') && in_array('bank_account_number', $m->fields, true));

    // Payouts wait until someone with KYC access checks the new account
    expect(app(SellerPayoutLookupInterface::class)->getSellerPayoutDetails($seller->id)?->isBankDetailsVerified)->toBeFalse();

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.sellers-show', ['sellerProfile' => $seller])
        ->assertSeeHtml('data-test="details-history"')
        ->assertSee('Asha Toys Pvt Ltd')
        ->assertSee('••••••••7777')
        ->call('markBankVerified');

    expect($seller->fresh()->isBankVerified())->toBeTrue()
        ->and(app(SellerPayoutLookupInterface::class)->getSellerPayoutDetails($seller->id)?->isBankDetailsVerified)->toBeTrue();
});

test('a GSTIN must carry the seller\'s PAN and match the pickup state', function () {
    $seller = bizSeller();
    app(SellerBusinessDetailsService::class)->allowEditing($seller, bizAdmin([AdminPermissions::SELLERS_MANAGE]));

    // Another PAN inside the GSTIN
    Livewire::actingAs($seller->user)
        ->test('pages::seller.profile')
        ->set('biz.gstin', '27PQRST6789K1Z2')
        ->call('saveBusinessDetails')
        ->assertHasErrors('biz.gstin');

    // Karnataka GSTIN with a Maharashtra pickup
    Livewire::actingAs($seller->user)
        ->test('pages::seller.profile')
        ->set('biz.gstin', '29ABCDE1234F1Z5')
        ->call('saveBusinessDetails')
        ->assertHasErrors('biz.pickup_state');

    // Bad formats
    Livewire::actingAs($seller->user)
        ->test('pages::seller.profile')
        ->set('biz.pan', 'ABC123')
        ->set('biz.ifsc', 'HDFC1234')
        ->set('biz.pickup_postal_code', '41100')
        ->set('biz.bank_account_number', '12345678901')
        ->set('biz.bank_account_number_confirmation', '12345678902')
        ->call('saveBusinessDetails')
        ->assertHasErrors(['biz.pan', 'biz.ifsc', 'biz.pickup_postal_code', 'biz.bank_account_number']);

    // Moving to another state with that state's GSTIN for the same PAN is allowed
    Livewire::actingAs($seller->user)
        ->test('pages::seller.profile')
        ->set('biz.gstin', '29abcde1234f1z5')
        ->set('biz.pickup_city', 'Bengaluru')
        ->set('biz.pickup_state', 'Karnataka')
        ->set('biz.pickup_postal_code', '560001')
        ->call('saveBusinessDetails')
        ->assertHasNoErrors();

    $seller->refresh();
    expect($seller->gstin)->toBe('29ABCDE1234F1Z5')
        ->and($seller->pickup_state)->toBe('Karnataka')
        ->and($seller->bank_account_number)->toBe('111122223333')
        ->and($seller->bank_updated_at)->toBeNull();
});

test('orders placed before the change keep the old seller details', function () {
    $seller = bizSeller();
    $order = Order::create([
        'order_number' => 'KH-'.fake()->unique()->numerify('#####'),
        'user_id' => User::factory()->create()->id,
        'checkout_intent_id' => 'intent-'.fake()->uuid(),
        'status' => OrderStatus::Placed,
        'delivery_address' => ['name' => 'Priya', 'phone' => '9876543210', 'address_line' => '1 Road', 'city' => 'Pune', 'pincode' => '411001'],
        'delivery_state' => 'Maharashtra',
        'payment_method' => PaymentMethod::CashOnDelivery,
        'payment_status' => PaymentStatus::Pending,
        'items_mrp_total' => 10000, 'discount_total' => 0, 'delivery_fee' => 0, 'grand_total' => 10000,
        'placed_at' => now(),
    ]);
    $so = SellerOrder::create([
        'order_id' => $order->id,
        'seller_profile_id' => $seller->id,
        ...SellerOrder::sellerColumns(SellerSnapshot::fromProfile($seller)),
        'status' => SellerOrderStatus::Placed,
        'subtotal' => 10000, 'discount_total' => 0, 'grand_total' => 10000,
        'placed_at' => now(),
    ]);

    app(SellerBusinessDetailsService::class)->allowEditing($seller, bizAdmin([AdminPermissions::SELLERS_MANAGE]));
    Livewire::actingAs($seller->user)
        ->test('pages::seller.profile')
        ->assertSeeHtml('data-test="unshipped-warning"')
        ->set('biz.legal_name', 'New Name Pvt Ltd')
        ->set('biz.pickup_address_line1', '7 Warehouse Lane')
        ->call('saveBusinessDetails')
        ->assertHasNoErrors();

    expect($so->fresh()->sellerSnapshot()->legalName)->toBe('Asha Toys LLP')
        ->and($so->fresh()->sellerSnapshot()->pickup->line1)->toBe('12 Market Road');
});

test('an unlock runs out, and admin can lock it again early', function () {
    $seller = bizSeller();
    $admin = bizAdmin([AdminPermissions::SELLERS_VIEW, AdminPermissions::SELLERS_MANAGE]);
    $service = app(SellerBusinessDetailsService::class);

    $service->allowEditing($seller, $admin, 2);
    $this->travel(3)->days();
    expect($seller->fresh()->canEditBusinessDetails())->toBeFalse();

    $service->allowEditing($seller, $admin);
    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.sellers-show', ['sellerProfile' => $seller->fresh()])
        ->call('lockDetailsEdit');
    expect($seller->fresh()->canEditBusinessDetails())->toBeFalse();
});

test('staff without manage permission cannot unlock, and without KYC cannot mark a bank account checked', function () {
    $seller = bizSeller(['bank_updated_at' => now()]);

    Livewire::actingAs(bizAdmin([AdminPermissions::SELLERS_VIEW]), 'admin')
        ->test('pages::admin.sellers-show', ['sellerProfile' => $seller])
        ->assertDontSeeHtml('data-test="details-allow-btn"')
        ->call('allowDetailsEdit')
        ->assertForbidden();

    Livewire::actingAs(bizAdmin([AdminPermissions::SELLERS_VIEW, AdminPermissions::SELLERS_MANAGE]), 'admin')
        ->test('pages::admin.sellers-show', ['sellerProfile' => $seller])
        ->assertSeeHtml('data-test="bank-unverified"')
        ->assertDontSeeHtml('data-test="bank-verify-btn"')
        ->call('markBankVerified')
        ->assertForbidden();

    expect($seller->fresh()->isBankVerified())->toBeFalse();
});
