<?php

use App\Billing\Enums\BillingMethod;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Mail\BillingNotice;
use App\Billing\Models\BillingSetting;
use App\Billing\Models\MerchantSubscription;
use App\Billing\Models\Plan;
use App\Billing\Services\BillingAccess;
use App\Billing\Services\BillingService;
use App\Fees\Contracts\FeeCalculatorInterface;
use App\Fees\DTOs\FeeQuoteInput;
use App\Models\Admin;
use App\Models\SellerProfile;
use App\Models\User;
use App\Stores\Enums\StoreStaffRole;
use Database\Seeders\FeeScheduleSeeder;
use Illuminate\Support\Facades\Mail;

// Chunk 6, Phase 3: grace, lapse (stores hidden, panel read-only), reactivation and plan commission

beforeEach(function () {
    Mail::fake();
    $this->starter = Plan::query()->create(['code' => 'starter', 'name' => 'Starter', 'monthly_price_paise' => 49900]);
    BillingSetting::current()->update(['trial_plan_id' => $this->starter->id, 'trial_days' => 30, 'grace_days' => 7]);
    $this->merchant = SellerProfile::factory()->approved()->create();
    $this->store = testStore($this->merchant->id);
    $this->store->forceFill(['lat' => 28.57, 'lng' => 77.32, 'delivery_radius_m' => 3500, 'is_open' => true])->save();
    $this->sub = app(BillingService::class)->startTrial($this->merchant);
});

function lapse(MerchantSubscription $sub): void
{
    $sub->update(['status' => SubscriptionStatus::Lapsed, 'grace_ends_at' => now()->subHour()]);
}

test('the trial ending starts the grace days; when they run out selling pauses; reminders go once', function () {
    $this->travel(27)->days();
    $this->artisan('billing:sweep')->expectsOutputToContain('reminders: 1')->assertSuccessful();
    $this->artisan('billing:sweep')->expectsOutputToContain('reminders: 0')->assertSuccessful();
    Mail::assertQueued(BillingNotice::class, fn (BillingNotice $m) => $m->kind === 'trial_ending');

    $this->travel(4)->days(); // trial over
    $this->artisan('billing:sweep')->expectsOutputToContain('Payment due: 1')->assertSuccessful();
    $sub = $this->sub->fresh();
    expect($sub->status)->toBe(SubscriptionStatus::PastDue)
        ->and($sub->grace_ends_at->equalTo($sub->trial_ends_at->copy()->addDays(7)))->toBeTrue();
    expect(app(BillingAccess::class)->isServing($this->merchant->id))->toBeTrue();

    $this->travel(8)->days();
    $this->artisan('billing:sweep')->expectsOutputToContain('paused: 1')->assertSuccessful();
    expect($this->sub->fresh()->status)->toBe(SubscriptionStatus::Lapsed);
    Mail::assertQueued(BillingNotice::class, fn (BillingNotice $m) => $m->kind === 'lapsed');
});

test('complimentary plans never lapse; a Razorpay trial waits a day for the first charge', function () {
    $free = app(BillingService::class)->assign($this->merchant, $this->starter, SubscriptionStatus::Complimentary, Admin::factory()->superAdmin()->create(), 'Pilot');
    $other = SellerProfile::factory()->approved()->create();
    $rzp = MerchantSubscription::query()->create([
        'merchant_id' => $other->id, 'plan_id' => $this->starter->id, 'plan_snapshot' => $this->starter->snapshot(), 'status' => SubscriptionStatus::Trialing,
        'billing' => BillingMethod::Razorpay, 'trial_ends_at' => now()->subHours(2), 'razorpay_subscription_id' => 'sub_x', 'razorpay_mode' => 'test',
    ]);

    $this->artisan('billing:sweep');
    expect($rzp->fresh()->status)->toBe(SubscriptionStatus::Trialing);
    $this->travel(1)->days();
    $this->artisan('billing:sweep');
    expect($rzp->fresh()->status)->toBe(SubscriptionStatus::PastDue);

    $this->travel(400)->days();
    $this->artisan('billing:sweep');
    expect($free->fresh()->status)->toBe(SubscriptionStatus::Complimentary);
});

test('a lapsed merchant leaves the customer app; paying brings the stores back', function () {
    $this->getJson('/api/v1/customer/stores/nearby?lat=28.57&lng=77.32')->assertOk()->assertJsonPath('data.0.id', $this->store->id);

    lapse($this->sub);
    $this->getJson('/api/v1/customer/stores/nearby?lat=28.57&lng=77.32')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/customer/serviceability?lat=28.57&lng=77.32')->assertOk()->assertJsonPath('data.serviceable', false);
    $this->withHeader('X-Store-Id', $this->store->id)->getJson('/api/v1/customer/home')->assertUnprocessable();

    app(BillingService::class)->assign($this->merchant, $this->starter, SubscriptionStatus::Active, Admin::factory()->superAdmin()->create(), 'Paid by UPI', 1, 'UTR9');
    $this->getJson('/api/v1/customer/stores/nearby?lat=28.57&lng=77.32')->assertOk()->assertJsonPath('data.0.id', $this->store->id);
});

test('lapsed: the panel and app are read-only, open orders can be finished, money pages stay open', function () {
    $order = appTestOrder(User::factory()->create(), $this->merchant, 'accepted', store: $this->store);
    lapse($this->sub);
    $owner = staffToken($this->merchant->user);

    $this->withToken($owner)->withHeader('X-Store-Id', $this->store->id);
    $this->getJson('/api/v1/seller/products')->assertForbidden()
        ->assertJsonPath('error.message', 'Selling is paused because the plan is unpaid. The owner can pay on the website to switch it back on.');
    $this->postJson('/api/v1/seller/riders', ['phone' => '9811100005'])->assertForbidden();
    $this->getJson('/api/v1/seller/orders')->assertOk();
    $this->postJson("/api/v1/seller/orders/{$order->id}/advance")->assertOk();
    $this->getJson('/api/v1/seller/payouts')->assertOk();
    $this->getJson('/api/v1/seller/billing')->assertOk()->assertJsonPath('data.plan.sellingPaused', true);

    // Website: catalogue and riders send the owner to pay; the overview stays, with the banner
    $this->actingAs($this->merchant->user);
    $this->get(route('seller.products.index'))->assertRedirect(route('seller.billing'));
    $this->get(route('seller.riders'))->assertRedirect(route('seller.billing'));
    $this->get(route('seller.dashboard'))->assertOk()->assertSee('Selling is paused');
    $this->get(route('seller.billing'))->assertOk()->assertSee('Choose a plan below to switch selling back on');

    // A picker of the lapsed merchant still packs
    $picker = staffMember($this->store, StoreStaffRole::Picker);
    $this->withToken(staffToken($picker))->getJson('/api/v1/seller/orders')->assertOk();
});

test('a payment-due merchant keeps selling until the grace ends', function () {
    $this->sub->update(['status' => SubscriptionStatus::PastDue, 'grace_ends_at' => now()->addDays(3)]);

    $this->getJson('/api/v1/customer/stores/nearby?lat=28.57&lng=77.32')->assertOk()->assertJsonCount(1, 'data');
    $this->withToken(staffToken($this->merchant->user))->withHeader('X-Store-Id', $this->store->id)->getJson('/api/v1/seller/products')->assertOk();
    $this->actingAs($this->merchant->user)->get(route('seller.dashboard'))->assertOk()->assertSee('Your plan payment is due');
});

test('a plan commission rate replaces the schedule rate for orders placed while on it', function () {
    $this->seed(FeeScheduleSeeder::class);
    $fees = app(FeeCalculatorInterface::class);
    $quote = fn (?int $merchantId, $at) => $fees->quoteWithoutShipping(new FeeQuoteInput(
        pricePaise: 10000, productGstRate: 5, paymentMethod: 'online', effectiveDate: $at, merchantId: $merchantId,
    ));
    $scheduleRate = $quote(null, now())->commissionRateBps;
    $before = now()->subMinute();

    $this->travel(1)->minutes();
    $lowCommission = Plan::query()->create(['code' => 'partner', 'name' => 'Partner', 'monthly_price_paise' => 99900, 'commission_bps' => 250]);
    app(BillingService::class)->assign($this->merchant, $lowCommission, SubscriptionStatus::Complimentary, Admin::factory()->superAdmin()->create(), 'Partner deal');

    expect($quote($this->merchant->id, now())->commissionRateBps)->toBe(250)
        ->and($quote($this->merchant->id, $before)->commissionRateBps)->toBe($scheduleRate)
        ->and($quote(SellerProfile::factory()->approved()->create()->id, now())->commissionRateBps)->toBe($scheduleRate);
});

test('the owner cancelling at period end is cancelled when the paid month ends', function () {
    $this->sub->update(['status' => SubscriptionStatus::Active, 'billing' => BillingMethod::Razorpay, 'trial_ends_at' => null,
        'current_period_end' => now()->addDays(2), 'cancel_at_period_end' => true, 'razorpay_subscription_id' => 'sub_c', 'razorpay_mode' => 'test']);

    $this->artisan('billing:sweep');
    expect($this->sub->fresh()->status)->toBe(SubscriptionStatus::Active);
    $this->travel(3)->days();
    $this->artisan('billing:sweep')->expectsOutputToContain('cancelled: 1');
    expect($this->sub->fresh()->status)->toBe(SubscriptionStatus::Cancelled);
    $this->getJson('/api/v1/customer/stores/nearby?lat=28.57&lng=77.32')->assertOk()->assertJsonCount(0, 'data');
});
