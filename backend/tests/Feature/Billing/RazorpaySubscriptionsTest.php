<?php

use App\Billing\Enums\BillingMethod;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Mail\SubscriptionInvoiceIssued;
use App\Billing\Models\BillingSetting;
use App\Billing\Models\MerchantSubscription;
use App\Billing\Models\Plan;
use App\Billing\Models\SubscriptionCheckout;
use App\Billing\Models\SubscriptionInvoice;
use App\Billing\Services\BillingService;
use App\Billing\Services\SubscriptionPaymentService;
use App\Models\Admin;
use App\Models\SellerProfile;
use App\Payments\Models\PaymentSetting;
use App\Payments\Services\PaymentSettingsService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

// Chunk 6, Phase 2: Razorpay Subscriptions, webhooks, reconcile and GST invoices (Razorpay faked)

function subWebhook($test, string $type, string $subscriptionId, array $subscription = [], ?array $payment = null, ?string $eventId = null)
{
    $payload = ['entity' => 'event', 'event' => $type, 'payload' => array_filter([
        'subscription' => ['entity' => ['id' => $subscriptionId, 'status' => 'active'] + $subscription],
        'payment' => $payment !== null ? ['entity' => $payment] : null,
    ])];
    $body = json_encode($payload);

    return $test->call('POST', '/webhooks/payments/razorpay', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'whsec'),
        'HTTP_X_RAZORPAY_EVENT_ID' => $eventId ?? 'evt_'.uniqid(),
    ], $body);
}

beforeEach(function () {
    Mail::fake();
    config([
        'payments.gateways.razorpay.test.key_id' => 'rzp_test_bill',
        'payments.gateways.razorpay.test.key_secret' => 'secret',
        'payments.gateways.razorpay.webhook_secret' => 'whsec',
    ]);
    Cache::forget(PaymentSettingsService::CACHE_KEY);
    PaymentSetting::create(['cod_enabled' => true, 'online_enabled' => true, 'online_gateway' => 'razorpay', 'mode' => 'test', 'pending_expiry_minutes' => 30]);

    $this->starter = Plan::query()->create(['code' => 'starter', 'name' => 'Starter', 'monthly_price_paise' => 49900, 'max_stores' => 1]);
    $this->growth = Plan::query()->create(['code' => 'growth', 'name' => 'Growth', 'monthly_price_paise' => 149900, 'max_stores' => 3]);
    BillingSetting::current()->update(['trial_plan_id' => $this->starter->id, 'trial_days' => 30, 'grace_days' => 7]);

    $this->merchant = SellerProfile::factory()->approved()->create(['pickup_state' => 'Haryana', 'gstin' => '06AAAAA0000A1Z5']);
    $this->trial = app(BillingService::class)->startTrial($this->merchant);

    $this->subCounter = 0;
    Http::fake(function (HttpRequest $r) {
        $path = parse_url($r->url(), PHP_URL_PATH);

        return match (true) {
            $r->method() === 'POST' && str_ends_with($path, '/v1/plans') => Http::response(['id' => 'plan_'.($r['item']['amount'])]),
            $r->method() === 'POST' && str_ends_with($path, '/v1/subscriptions') => Http::response(['id' => 'sub_'.(++$this->subCounter), 'status' => 'created']),
            $r->method() === 'POST' && str_contains($path, '/cancel') => Http::response(['id' => basename(dirname($path)), 'status' => 'cancelled']),
            default => null, // left to later fakes
        };
    });
});

function approveCheckout($test, string $subscriptionId): void
{
    $signature = hash_hmac('sha256', 'pay_auth|'.$subscriptionId, 'secret');
    app(SubscriptionPaymentService::class)->confirm($test->merchant, 'pay_auth', $subscriptionId, $signature);
}

test('choosing a plan during the trial makes a Razorpay plan with GST and a subscription that starts when the trial ends', function () {
    $checkout = app(SubscriptionPaymentService::class)->startCheckout($this->merchant, $this->growth);

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/plans') && $r['item']['amount'] === 176882 && $r['period'] === 'monthly');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/subscriptions') && $r['plan_id'] === 'plan_176882'
        && $r['start_at'] === $this->trial->trial_ends_at->getTimestamp() && $r['notes']['merchant_id'] === (string) $this->merchant->id);
    expect($checkout->razorpay_subscription_id)->toBe('sub_1')->and($this->growth->fresh()->razorpay_plan_id_test)->toBe('plan_176882');

    // A second checkout reuses the Razorpay plan; a price change makes a new one next time
    app(SubscriptionPaymentService::class)->startCheckout($this->merchant, $this->growth);
    Http::assertSentCount(3);
    $this->growth->update(['monthly_price_paise' => 159900]);
    expect($this->growth->fresh()->razorpay_plan_id_test)->toBeNull();
});

test('approving the mandate moves the merchant to the plan now and keeps the trial; a bad signature is refused', function () {
    app(SubscriptionPaymentService::class)->startCheckout($this->merchant, $this->growth);

    expect(fn () => app(SubscriptionPaymentService::class)->confirm($this->merchant, 'pay_x', 'sub_1', 'bad'))->toThrow(DomainException::class);

    approveCheckout($this, 'sub_1');
    $current = app(BillingService::class)->current($this->merchant->id);
    expect($current->planName())->toBe('Growth')
        ->and($current->billing)->toBe(BillingMethod::Razorpay)
        ->and($current->status)->toBe(SubscriptionStatus::Trialing)
        ->and($current->trial_ends_at->equalTo($this->trial->trial_ends_at))->toBeTrue()
        ->and($this->trial->fresh()->ended_at)->not->toBeNull();

    // The authenticated webhook afterwards changes nothing
    subWebhook($this, 'subscription.authenticated', 'sub_1')->assertOk();
    expect(MerchantSubscription::query()->where('merchant_id', $this->merchant->id)->count())->toBe(2);
});

test('each charge activates the month and issues one GST invoice, even when Razorpay sends it twice', function () {
    app(SubscriptionPaymentService::class)->startCheckout($this->merchant, $this->starter);
    // Mandate approved in Checkout but the browser closed: the webhook does the switch
    subWebhook($this, 'subscription.authenticated', 'sub_1')->assertOk();

    $start = now()->addDays(30)->startOfMinute();
    $charge = fn (string $eventId) => subWebhook($this, 'subscription.charged', 'sub_1',
        ['current_start' => $start->getTimestamp(), 'current_end' => $start->copy()->addMonth()->getTimestamp()],
        ['id' => 'pay_CH1', 'amount' => 58882, 'status' => 'captured'], $eventId);

    $charge('evt_1')->assertOk();
    $charge('evt_1')->assertOk();
    $charge('evt_2')->assertOk();

    $current = app(BillingService::class)->current($this->merchant->id);
    expect($current->status)->toBe(SubscriptionStatus::Active)
        ->and($current->trial_ends_at)->toBeNull()
        ->and($current->current_period_end->getTimestamp())->toBe($start->copy()->addMonth()->getTimestamp());

    $invoice = SubscriptionInvoice::sole();
    expect($invoice->number)->toStartWith('SB')
        ->and($invoice->total_paise)->toBe(58882)
        ->and($invoice->taxable_paise)->toBe(49900)
        ->and($invoice->cgst_paise + $invoice->sgst_paise)->toBe(8982)
        ->and($invoice->igst_paise)->toBe(0)
        ->and($invoice->recipient['gstin'])->toBe('06AAAAA0000A1Z5');
    Mail::assertQueued(SubscriptionInvoiceIssued::class, 1);

    $this->actingAs($this->merchant->user)->get(route('seller.billing.invoices.show', $invoice->id))->assertOk()->assertSee($invoice->number);
    $other = SellerProfile::factory()->approved()->create();
    $this->actingAs($other->user)->get(route('seller.billing.invoices.show', $invoice->id))->assertNotFound();
});

test('a merchant in another state gets IGST', function () {
    $this->merchant->update(['pickup_state' => 'Delhi']);
    app(SubscriptionPaymentService::class)->startCheckout($this->merchant, $this->starter);
    subWebhook($this, 'subscription.authenticated', 'sub_1');
    subWebhook($this, 'subscription.charged', 'sub_1', [], ['id' => 'pay_D1', 'amount' => 58882]);

    expect(SubscriptionInvoice::sole())->igst_paise->toBe(8982)->cgst_paise->toBe(0);
});

test('a failed charge starts the grace period; a later payment clears it', function () {
    app(SubscriptionPaymentService::class)->startCheckout($this->merchant, $this->starter);
    subWebhook($this, 'subscription.authenticated', 'sub_1');
    subWebhook($this, 'subscription.charged', 'sub_1', [], ['id' => 'pay_1', 'amount' => 58882]);

    subWebhook($this, 'subscription.pending', 'sub_1')->assertOk();
    $current = app(BillingService::class)->current($this->merchant->id);
    expect($current->status)->toBe(SubscriptionStatus::PastDue)
        ->and((int) round(now()->diffInDays($current->grace_ends_at)))->toBe(7);

    subWebhook($this, 'subscription.halted', 'sub_1')->assertOk();
    expect(app(BillingService::class)->current($this->merchant->id)->grace_ends_at->equalTo($current->grace_ends_at))->toBeTrue();

    subWebhook($this, 'subscription.charged', 'sub_1', [], ['id' => 'pay_2', 'amount' => 58882]);
    $current->refresh();
    expect($current->status)->toBe(SubscriptionStatus::Active)->and($current->grace_ends_at)->toBeNull();
    expect(SubscriptionInvoice::query()->count())->toBe(2);
});

test('changing plan while paid starts the new charge after the paid month and stops the old one then', function () {
    app(SubscriptionPaymentService::class)->startCheckout($this->merchant, $this->starter);
    subWebhook($this, 'subscription.authenticated', 'sub_1');
    $end = now()->addDays(20);
    subWebhook($this, 'subscription.charged', 'sub_1', ['current_start' => now()->subDays(10)->getTimestamp(), 'current_end' => $end->getTimestamp()], ['id' => 'pay_1', 'amount' => 58882]);

    $checkout = app(SubscriptionPaymentService::class)->startCheckout($this->merchant, $this->growth);
    expect($checkout->starts_at->getTimestamp())->toBe($end->getTimestamp());
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/subscriptions') && ($r['start_at'] ?? null) === $end->getTimestamp());

    approveCheckout($this, 'sub_2');
    $current = app(BillingService::class)->current($this->merchant->id);
    expect($current->planName())->toBe('Growth')->and($current->status)->toBe(SubscriptionStatus::Active)
        ->and($current->current_period_end->getTimestamp())->toBe($end->getTimestamp());
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/subscriptions/sub_1/cancel') && $r['cancel_at_cycle_end'] === 1);

    // The old subscription's cancellation webhook leaves the new plan alone
    subWebhook($this, 'subscription.cancelled', 'sub_1')->assertOk();
    expect(app(BillingService::class)->current($this->merchant->id)->status)->toBe(SubscriptionStatus::Active);
});

test('the owner cancels at the end of the paid month; Razorpay then reports it cancelled', function () {
    app(SubscriptionPaymentService::class)->startCheckout($this->merchant, $this->starter);
    subWebhook($this, 'subscription.authenticated', 'sub_1');

    app(SubscriptionPaymentService::class)->cancel($this->merchant);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/subscriptions/sub_1/cancel') && $r['cancel_at_cycle_end'] === 1);
    expect(app(BillingService::class)->current($this->merchant->id)->cancel_at_period_end)->toBeTrue();

    subWebhook($this, 'subscription.cancelled', 'sub_1')->assertOk();
    expect(app(BillingService::class)->current($this->merchant->id)->status)->toBe(SubscriptionStatus::Cancelled);
});

test('an admin recording a manual payment issues the GST invoice for the months paid', function () {
    app(BillingService::class)->assign($this->merchant, $this->starter, SubscriptionStatus::Active, Admin::factory()->superAdmin()->create(), 'Paid by bank transfer', 3, 'UTR123');

    $invoice = SubscriptionInvoice::sole();
    expect($invoice->total_paise)->toBe(58882 * 3)->and($invoice->manual_reference)->toBe('UTR123')->and($invoice->razorpay_payment_id)->toBeNull();
});

test('reconcile catches a charge whose webhook never came', function () {
    app(SubscriptionPaymentService::class)->startCheckout($this->merchant, $this->starter);
    subWebhook($this, 'subscription.authenticated', 'sub_1');

    Http::fake([
        'api.razorpay.com/v1/subscriptions/sub_1' => Http::response(['id' => 'sub_1', 'status' => 'active', 'current_start' => now()->getTimestamp(), 'current_end' => now()->addMonth()->getTimestamp()]),
        'api.razorpay.com/v1/invoices*' => Http::response(['items' => [['id' => 'inv_1', 'status' => 'paid', 'payment_id' => 'pay_MISSED', 'amount_paid' => 58882, 'billing_start' => now()->getTimestamp(), 'billing_end' => now()->addMonth()->getTimestamp()]]]),
    ]);

    $this->artisan('billing:reconcile')->assertSuccessful();
    $this->artisan('billing:reconcile')->assertSuccessful();

    expect(SubscriptionInvoice::query()->where('razorpay_payment_id', 'pay_MISSED')->count())->toBe(1)
        ->and(app(BillingService::class)->current($this->merchant->id)->status)->toBe(SubscriptionStatus::Active);
});

test('the billing page offers online payment only when Razorpay is set up', function () {
    $this->actingAs($this->merchant->user)->get(route('seller.billing'))->assertOk()->assertSee('Choose Growth');

    config(['payments.gateways.razorpay.test.key_id' => null]);
    $this->actingAs($this->merchant->user)->get(route('seller.billing'))->assertOk()->assertDontSee('Choose Growth')->assertSee('contact support');
});

test('unknown subscription webhooks are acknowledged and noted', function () {
    subWebhook($this, 'subscription.charged', 'sub_unknown', [], ['id' => 'pay_u', 'amount' => 100])->assertOk();
    expect(SubscriptionCheckout::query()->count())->toBe(0)->and(SubscriptionInvoice::query()->count())->toBe(0);
});
