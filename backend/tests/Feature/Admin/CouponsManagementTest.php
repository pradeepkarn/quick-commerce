<?php

use App\Coupons\Enums\CouponFundedBy;
use App\Coupons\Enums\CouponStatus;
use App\Coupons\Enums\DiscountType;
use App\Coupons\Enums\RedemptionStatus;
use App\Coupons\Models\Coupon;
use App\Coupons\Models\CouponRedemption;
use App\Models\Admin;
use Livewire\Livewire;

test('admin with view permission can access coupons index', function () {
    $admin = Admin::factory()->superAdmin()->create();

    Coupon::create([
        'code' => 'DIWALI50',
        'name' => 'Diwali Dhamaka',
        'status' => CouponStatus::Active,
        'discount_type' => DiscountType::Fixed,
        'discount_value' => 5000,
        'funded_by' => CouponFundedBy::Platform,
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.coupons.index')
        ->assertOk()
        ->assertSee('DIWALI50')
        ->assertSee('Diwali Dhamaka');
});

test('admin can create coupon with platform funding', function () {
    $admin = Admin::factory()->superAdmin()->create();

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.coupons.create')
        ->set('code', 'NEWYEAR20')
        ->set('name', 'New Year Offer')
        ->set('discount_type', 'percentage')
        ->set('discount_value', '20')
        ->set('max_discount', '100') // ₹100
        ->set('min_order_amount', '500') // ₹500
        ->set('funded_by', 'platform')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.coupons.index'));

    $coupon = Coupon::where('code', 'NEWYEAR20')->first();
    expect($coupon)->not->toBeNull()
        ->and($coupon->discount_value)->toBe(20)
        ->and($coupon->max_discount)->toBe(10000) // 10,000 paise
        ->and($coupon->min_order_amount)->toBe(50000) // 50,000 paise
        ->and($coupon->funded_by)->toBe(CouponFundedBy::Platform);
});

test('rule 4: creating with seller funding is blocked in admin form with validation message', function () {
    $admin = Admin::factory()->superAdmin()->create();

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.coupons.create')
        ->set('code', 'SELLERPROMO')
        ->set('name', 'Seller Promo')
        ->set('discount_type', 'fixed')
        ->set('discount_value', '50')
        ->set('funded_by', 'seller')
        ->call('save')
        ->assertHasErrors(['funded_by' => 'Seller-funded coupons are not supported in this phase.'])
        ->assertSee('Seller-funded coupons are not supported in this phase.');

    expect(Coupon::where('code', 'SELLERPROMO')->exists())->toBeFalse();
});

test('rule 4: updating with seller funding is blocked in admin edit form with validation message', function () {
    $admin = Admin::factory()->superAdmin()->create();

    $coupon = Coupon::create([
        'code' => 'PLATFORM1',
        'name' => 'Platform 1',
        'status' => CouponStatus::Active,
        'discount_type' => DiscountType::Fixed,
        'discount_value' => 1000,
        'funded_by' => CouponFundedBy::Platform,
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.coupons.edit', ['coupon' => $coupon])
        ->set('funded_by', 'seller')
        ->call('update')
        ->assertHasErrors(['funded_by' => 'Seller-funded coupons are not supported in this phase.'])
        ->assertSee('Seller-funded coupons are not supported in this phase.');

    expect($coupon->fresh()->funded_by)->toBe(CouponFundedBy::Platform);
});

test('admin can toggle coupon status between active and paused', function () {
    $admin = Admin::factory()->superAdmin()->create();

    $coupon = Coupon::create([
        'code' => 'TOGGLEME',
        'name' => 'Toggle Me',
        'status' => CouponStatus::Active,
        'discount_type' => DiscountType::Fixed,
        'discount_value' => 1000,
        'funded_by' => CouponFundedBy::Platform,
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.coupons.index')
        ->call('toggleStatus', $coupon->id);

    expect($coupon->fresh()->status)->toBe(CouponStatus::Paused);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.coupons.index')
        ->call('toggleStatus', $coupon->id);

    expect($coupon->fresh()->status)->toBe(CouponStatus::Active);
});

test('duplicate coupon generates a unique code and draft status', function () {
    $admin = Admin::factory()->superAdmin()->create();

    $coupon = Coupon::create([
        'code' => 'ORIGINAL',
        'name' => 'Original Coupon',
        'status' => CouponStatus::Active,
        'discount_type' => DiscountType::Percentage,
        'discount_value' => 15,
        'funded_by' => CouponFundedBy::Platform,
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.coupons.index')
        ->call('duplicate', $coupon->id);

    $cloned = Coupon::where('name', 'Copy of Original Coupon')->first();
    expect($cloned)->not->toBeNull()
        ->and($cloned->status)->toBe(CouponStatus::Draft)
        ->and($cloned->code)->not->toBe('ORIGINAL')
        ->and($cloned->code)->not->toContain('_COPY') // generated unique code
        ->and(strlen($cloned->code))->toBe(8);
});

test('delete is permitted only if never redeemed and prevented once redeemed', function () {
    $admin = Admin::factory()->superAdmin()->create();

    $coupon = Coupon::create([
        'code' => 'DELETEABLE',
        'name' => 'Delete Me',
        'status' => CouponStatus::Draft,
        'discount_type' => DiscountType::Fixed,
        'discount_value' => 1000,
        'funded_by' => CouponFundedBy::Platform,
    ]);

    // 1. Delete succeeds when no redemptions exist
    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.coupons.index')
        ->call('deleteCoupon', $coupon->id);

    expect(Coupon::where('code', 'DELETEABLE')->exists())->toBeFalse();

    // 2. Coupon with redemption cannot be deleted
    $redeemedCoupon = Coupon::create([
        'code' => 'REDEEMED',
        'name' => 'Redeemed Coupon',
        'status' => CouponStatus::Active,
        'discount_type' => DiscountType::Fixed,
        'discount_value' => 1000,
        'funded_by' => CouponFundedBy::Platform,
    ]);

    CouponRedemption::create([
        'coupon_id' => $redeemedCoupon->id,
        'coupon_code' => 'REDEEMED',
        'customer_reference' => '1',
        'order_reference' => 'ORD-1',
        'idempotency_key' => 'idem-1',
        'discount_amount' => 1000,
        'line_allocations' => [],
        'funded_by' => CouponFundedBy::Platform,
        'status' => 'redeemed',
        'redeemed_at' => now(),
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.coupons.index')
        ->call('deleteCoupon', $redeemedCoupon->id);

    expect(Coupon::where('code', 'REDEEMED')->exists())->toBeTrue();
});

test('rule 9: edit component detects historical lock when coupon has redemptions', function () {
    $admin = Admin::factory()->superAdmin()->create();

    $coupon = Coupon::create([
        'code' => 'LOCKED',
        'name' => 'Locked Coupon',
        'status' => CouponStatus::Active,
        'discount_type' => DiscountType::Percentage,
        'discount_value' => 25,
        'funded_by' => CouponFundedBy::Platform,
    ]);

    CouponRedemption::create([
        'coupon_id' => $coupon->id,
        'coupon_code' => 'LOCKED',
        'customer_reference' => '1',
        'order_reference' => 'ORD-LOCKED',
        'idempotency_key' => 'idem-locked',
        'discount_amount' => 2500,
        'line_allocations' => [],
        'funded_by' => CouponFundedBy::Platform,
        'status' => 'redeemed',
        'redeemed_at' => now(),
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.coupons.edit', ['coupon' => $coupon])
        ->assertOk()
        ->assertSee('Historical Audit Lock Active')
        ->assertSee('LOCKED');
});

test('discount given counts what each coupon took off orders, less what cancellations released', function () {
    $admin = Admin::factory()->superAdmin()->create();
    $coupon = Coupon::create([
        'code' => 'GIVEN10', 'name' => 'Given', 'status' => CouponStatus::Active, 'funded_by' => CouponFundedBy::Platform,
        'discount_type' => DiscountType::Fixed, 'discount_value' => 10000, 'usage_count' => 2,
    ]);
    foreach ([['app:A1', 10000, 0, RedemptionStatus::Redeemed], ['app:A2', 10000, 10000, RedemptionStatus::Released]] as [$ref, $amount, $released, $status]) {
        CouponRedemption::create([
            'coupon_id' => $coupon->id, 'coupon_code' => $coupon->code, 'customer_reference' => '1', 'order_reference' => $ref,
            'idempotency_key' => $ref, 'discount_amount' => $amount, 'line_allocations' => [], 'funded_by' => CouponFundedBy::Platform,
            'status' => $status, 'released_amount' => $released, 'redeemed_at' => now(),
        ]);
    }

    expect(Livewire::actingAs($admin, 'admin')->test('pages::admin.coupons.edit', ['coupon' => $coupon])->instance()->totalDiscountGiven)
        ->toBe(10000);
    expect(Livewire::actingAs($admin, 'admin')->test('pages::admin.coupons.index')->instance()->discountsGiven)
        ->toBe([$coupon->id => 10000]);
});
