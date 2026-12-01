<?php

use App\Coupons\Enums\CouponFundedBy;
use App\Coupons\Enums\CouponStatus;
use App\Coupons\Enums\DiscountType;
use App\Coupons\Models\Coupon;
use App\Models\Admin;
use Livewire\Livewire;

/**
 * A coupon promoted on the store: the top bar and the checkout hint.
 *
 * @param  array<string, mixed>  $attributes
 */
function promoCoupon(array $attributes = []): Coupon
{
    return Coupon::create([
        'code' => 'WELCOME10', 'name' => 'Welcome', 'status' => CouponStatus::Active, 'discount_type' => DiscountType::Percentage,
        'discount_value' => 10, 'max_discount' => 10000, 'min_order_amount' => 29900, 'first_order_only' => true,
        'funded_by' => CouponFundedBy::Platform, 'featured' => true, ...$attributes,
    ]);
}

test('nothing shows for a coupon that cannot be used', function (array $attributes) {
    config(['coupons.enabled' => true]);
    promoCoupon($attributes);

    $this->get('/')->assertOk()->assertDontSeeHtml('data-test="coupon-promo-bar"');
})->with([
    'not featured' => [['featured' => false]],
    'paused' => [['status' => CouponStatus::Paused]],
    'not started' => [['starts_at' => now()->addDay()]],
    'expired' => [['expires_at' => now()->subMinute()]],
    'used up' => [['usage_limit_total' => 5, 'usage_count' => 5]],
]);

test('switched off: no bar even with a featured coupon', function () {
    config(['coupons.enabled' => false]);
    promoCoupon();

    $this->get('/')->assertOk()->assertDontSeeHtml('data-test="coupon-promo-bar"');
});

test('an admin promotes a coupon from the coupon form, and can stop it', function () {
    $admin = Admin::factory()->superAdmin()->create();

    Livewire::actingAs($admin, 'admin')->test('pages::admin.coupons.create')
        ->set('code', 'NEWYEAR15')->set('name', 'New Year')->set('discount_type', 'percentage')->set('discount_value', '15')
        ->set('max_discount', '150')->set('min_order_amount', '399')
        ->set('featured', true)->set('promo_text', 'New Year: 15% off')
        ->call('save')->assertHasNoErrors();

    $coupon = Coupon::where('code', 'NEWYEAR15')->sole();
    expect($coupon->featured)->toBeTrue()->and($coupon->promo_text)->toBe('New Year: 15% off');

    Livewire::actingAs($admin, 'admin')->test('pages::admin.coupons.edit', ['coupon' => $coupon])
        ->set('featured', false)->call('update')->assertHasNoErrors();
    expect($coupon->fresh()->featured)->toBeFalse();
});
