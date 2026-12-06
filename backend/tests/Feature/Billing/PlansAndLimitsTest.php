<?php

use App\Billing\Enums\PlanLimit;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\PlanLimitReached;
use App\Billing\Models\BillingSetting;
use App\Billing\Models\MerchantSubscription;
use App\Billing\Models\Plan;
use App\Billing\Services\BillingService;
use App\Enums\ListingStatus;
use App\Models\Admin;
use App\Models\Listing;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Stores\Enums\StoreStaffRole;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// Chunk 6, Phase 1: plans, trials and limits, all managed in admin (docs/prompts/saas-billing.md)

function billingPlan(array $overrides = []): Plan
{
    return Plan::query()->create($overrides + [
        'code' => 'p'.fake()->unique()->numberBetween(1, 99999), 'name' => 'Starter', 'monthly_price_paise' => 49900,
        'max_stores' => 1, 'max_listings_per_store' => 2, 'max_staff' => 1, 'max_riders' => 1,
    ]);
}

function onPlan(SellerProfile $merchant, Plan $plan, SubscriptionStatus $as = SubscriptionStatus::Complimentary): MerchantSubscription
{
    return app(BillingService::class)->assign($merchant, $plan, $as, Admin::factory()->superAdmin()->create(), 'test');
}

beforeEach(function () {
    $this->starter = billingPlan(['code' => 'starter']);
    BillingSetting::current()->update(['trial_plan_id' => $this->starter->id, 'trial_days' => 30, 'auto_trial' => true]);
    $this->merchant = SellerProfile::factory()->approved()->create();
    $this->store = testStore($this->merchant->id);
});

test('approving a merchant starts the free trial on the trial plan; switched off, no plan', function () {
    Mail::fake();
    $admin = Admin::factory()->superAdmin()->create();
    $profile = SellerProfile::factory()->pending()->create();

    Livewire::actingAs($admin, 'admin')->test('pages::admin.sellers-show', ['sellerProfile' => $profile])->call('approveApplication')->assertHasNoErrors();

    $sub = app(BillingService::class)->current($profile->id);
    expect($sub)->not->toBeNull()
        ->and($sub->status)->toBe(SubscriptionStatus::Trialing)
        ->and($sub->planName())->toBe('Starter')
        ->and((int) round(now()->diffInDays($sub->trial_ends_at)))->toBe(30);

    BillingSetting::current()->update(['auto_trial' => false]);
    $other = SellerProfile::factory()->pending()->create();
    Livewire::actingAs($admin, 'admin')->test('pages::admin.sellers-show', ['sellerProfile' => $other])->call('approveApplication');
    expect(app(BillingService::class)->current($other->id))->toBeNull();
});

test('a merchant without a plan has no limits', function () {
    Store::factory()->create(['merchant_id' => $this->merchant->id]);
    Store::factory()->create(['merchant_id' => $this->merchant->id]);

    expect(Store::withoutGlobalScopes()->where('merchant_id', $this->merchant->id)->count())->toBe(3);
});

test('store limit: a second store is refused, with the plan in the message', function () {
    onPlan($this->merchant, $this->starter);

    expect(fn () => Store::factory()->create(['merchant_id' => $this->merchant->id]))
        ->toThrow(PlanLimitReached::class, 'Your Starter plan allows 1 store. Upgrade your plan to add more.');

    // Archiving one makes room; bringing it back needs room again
    $this->store->forceFill(['archived_at' => now()])->save();
    $second = Store::factory()->create(['merchant_id' => $this->merchant->id]);
    expect(fn () => $this->store->forceFill(['archived_at' => null])->save())->toThrow(PlanLimitReached::class);
    expect($second->exists)->toBeTrue();
});

test('products per store: the API answers plan_limit; pausing frees room and reactivating needs it', function () {
    onPlan($this->merchant, $this->starter);
    $a = makeSearchableProduct(['title' => 'Item A'], $this->merchant, $this->store);
    makeSearchableProduct(['title' => 'Item B'], $this->merchant, $this->store);

    $other = SellerProfile::factory()->approved()->create();
    $catalogue = makeSearchableProduct(['title' => 'Catalogue C'], $other);
    $variantId = (string) $catalogue->variants()->firstOrFail()->id;

    $this->withToken(staffToken($this->merchant->user))
        ->postJson('/api/v1/seller/listings', ['variantId' => $variantId, 'mrp' => 5000, 'price' => 4500, 'stock' => 3])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'plan_limit')
        ->assertJsonPath('error.message', 'Your Starter plan allows 2 products in each store. Upgrade your plan to add more.');

    $listingA = Listing::query()->where('store_id', $this->store->id)->where('product_variant_id', $a->variants()->firstOrFail()->id)->firstOrFail();
    $listingA->update(['status' => ListingStatus::Inactive, 'paused_at' => now()]);
    $this->postJson('/api/v1/seller/listings', ['variantId' => $variantId, 'mrp' => 5000, 'price' => 4500, 'stock' => 3])->assertCreated();

    expect(fn () => $listingA->update(['status' => ListingStatus::Active]))->toThrow(PlanLimitReached::class);
});

test('staff and riders: limits count people, and someone already on another store does not count twice', function () {
    onPlan($this->merchant, $this->starter);
    $owner = staffToken($this->merchant->user);

    $this->withToken($owner)->postJson("/api/v1/seller/stores/{$this->store->id}/staff", ['phone' => '9811100001', 'role' => 'picker'])->assertCreated();
    $this->postJson("/api/v1/seller/stores/{$this->store->id}/staff", ['phone' => '9811100002', 'role' => 'picker'])
        ->assertStatus(422)->assertJsonPath('error.code', 'plan_limit');
    // Same person, new role: no new seat
    $this->postJson("/api/v1/seller/stores/{$this->store->id}/staff", ['phone' => '9811100001', 'role' => 'manager'])->assertCreated();

    $this->postJson('/api/v1/seller/riders', ['phone' => '9811100003'])->assertCreated();
    $this->postJson('/api/v1/seller/riders', ['phone' => '9811100004'])
        ->assertStatus(422)->assertJsonPath('error.code', 'plan_limit')
        ->assertJsonPath('error.message', 'Your Starter plan allows 1 rider. Upgrade your plan to add more.');
});

test('a downgrade keeps what the merchant has; only adding is blocked; editing a plan leaves current subscribers alone', function () {
    $growth = billingPlan(['code' => 'growth', 'name' => 'Growth', 'max_stores' => 3]);
    onPlan($this->merchant, $growth);
    Store::factory()->create(['merchant_id' => $this->merchant->id]);

    onPlan($this->merchant, $this->starter);
    expect(Store::withoutGlobalScopes()->where('merchant_id', $this->merchant->id)->whereNull('archived_at')->count())->toBe(2);
    expect(fn () => Store::factory()->create(['merchant_id' => $this->merchant->id]))->toThrow(PlanLimitReached::class);

    $this->starter->update(['max_stores' => 5, 'name' => 'Starter Plus']);
    $current = app(BillingService::class)->current($this->merchant->id);
    expect($current->limit(PlanLimit::Stores))->toBe(1)->and($current->planName())->toBe('Starter');
    expect(MerchantSubscription::query()->where('merchant_id', $this->merchant->id)->count())->toBe(2);
});

test('admins manage plans, settings and a merchant’s plan; others cannot', function () {
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->superAdmin()->create();

    Livewire::actingAs($admin, 'admin')->test('pages::admin.billing.plans')
        ->call('create')
        ->set('form.name', 'Village')->set('form.code', 'village')->set('form.price_rupees', '199')
        ->set('form.max_stores', '1')->set('form.max_listings_per_store', '')
        ->call('save')->assertHasNoErrors();
    $village = Plan::query()->where('code', 'village')->firstOrFail();
    expect($village->monthly_price_paise)->toBe(19900)->and($village->max_listings_per_store)->toBeNull();

    Livewire::actingAs($admin, 'admin')->test('pages::admin.billing.settings')
        ->set('trial_days', '14')->set('grace_days', '3')->set('trial_plan_id', (string) $village->id)
        ->call('save')->assertHasNoErrors();
    expect(BillingSetting::current()->trial_days)->toBe(14)->and(BillingSetting::current()->trial_plan_id)->toBe($village->id);

    Livewire::actingAs($admin, 'admin')->test('pages::admin.billing.subscription-show', ['sellerProfile' => $this->merchant])
        ->set('assignPlanId', (string) $village->id)->set('assignAs', 'trialing')->set('assignNote', 'Pilot shop')
        ->call('assign')->assertHasNoErrors()
        ->set('extendDays', '10')->set('extendNote', 'Asked for more time')
        ->call('extendTrial')->assertHasNoErrors();
    $sub = app(BillingService::class)->current($this->merchant->id);
    expect($sub->status)->toBe(SubscriptionStatus::Trialing)
        ->and((int) round(now()->diffInDays($sub->trial_ends_at)))->toBe(24);

    $viewer = Admin::factory()->create();
    $role = Role::findOrCreate('Billing Viewer', 'admin');
    $role->syncPermissions([AdminPermissions::BILLING_SUBSCRIPTIONS_VIEW]);
    $viewer->assignRole($role);
    Livewire::actingAs($viewer, 'admin')->test('pages::admin.billing.subscription-show', ['sellerProfile' => $this->merchant])
        ->set('assignPlanId', (string) $village->id)->set('assignNote', 'nope')->call('assign')->assertForbidden();
    $this->actingAs($viewer, 'admin')->get(route('admin.billing.plans'))->assertForbidden();
    $this->actingAs($viewer, 'admin')->get(route('admin.billing.subscriptions'))->assertOk()->assertSee($this->merchant->store_name);
});

test('the owner sees the plan and usage on the website and in the app; managers do not', function () {
    app(BillingService::class)->startTrial($this->merchant);

    $this->actingAs($this->merchant->user)->get(route('seller.billing'))->assertOk()->assertSee('Starter')->assertSee('Free trial');

    $this->withToken(staffToken($this->merchant->user))->getJson('/api/v1/seller/billing')->assertOk()
        ->assertJsonPath('data.plan.name', 'Starter')
        ->assertJsonPath('data.plan.status', 'trialing')
        ->assertJsonPath('data.usage.0.label', 'Stores')
        ->assertJsonPath('data.usage.0.used', 1)
        ->assertJsonPath('data.usage.0.allowed', 1);

    $manager = staffMember($this->store, StoreStaffRole::Manager);
    $this->withToken(staffToken($manager))->getJson('/api/v1/seller/billing')->assertForbidden();
});

test('billing:start-trials gives approved merchants without a plan their trial, once', function () {
    $this->artisan('billing:start-trials')->expectsOutputToContain('Started 1 trial(s).')->assertSuccessful();
    $this->artisan('billing:start-trials')->expectsOutputToContain('Started 0 trial(s).')->assertSuccessful();
});
