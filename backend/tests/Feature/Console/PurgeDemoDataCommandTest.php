<?php

use App\Content\Enums\PageStatus;
use App\Content\Enums\PageType;
use App\Content\Models\ContentPage;
use App\Models\Admin;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('demo:purge deletes marketplace data and files but keeps admins and shop settings', function () {
    config(['app.demo_purge_enabled' => true]);
    Storage::fake('public');
    Storage::fake('local');
    Artisan::call('permissions:sync');

    $admin = Admin::factory()->create();
    $admin->assignRole(DB::table('roles')->where('guard_name', 'admin')->value('name'));
    ContentPage::create(['title' => 'About us', 'slug' => 'about-us', 'type' => PageType::Static, 'status' => PageStatus::Published]);
    makeSearchableProduct();
    User::factory()->count(2)->create();
    Storage::disk('public')->put('product-images/a.webp', 'x');
    Storage::disk('public')->put('branding/logo.png', 'x');
    Storage::disk('local')->put('seller-documents/pan.pdf', 'x');

    $this->artisan('demo:purge', ['--force' => true])->assertSuccessful();

    expect(Product::count())->toBe(0)
        ->and(SellerProfile::count())->toBe(0)
        ->and(User::count())->toBe(0)
        ->and(Admin::count())->toBe(1)
        ->and(DB::table('model_has_roles')->where('model_type', Admin::class)->count())->toBe(1)
        ->and(ContentPage::count())->toBe(1);

    Storage::disk('public')->assertMissing('product-images/a.webp');
    Storage::disk('public')->assertExists('branding/logo.png');
    Storage::disk('local')->assertMissing('seller-documents/pan.pdf');
});

test('outside the local environment demo:purge refuses without --force', function () {
    config(['app.demo_purge_enabled' => true]);
    $this->app['env'] = 'production';

    $this->artisan('demo:purge')->assertFailed();
});

test('demo:purge is switched off by default and deletes nothing, even with --force', function () {
    User::factory()->count(2)->create();

    $this->artisan('demo:purge', ['--force' => true])
        ->expectsOutputToContain('switched off')
        ->assertFailed();

    expect(User::count())->toBe(2);
});

test('demo:purge refuses once a live payment has been captured, even when switched on', function () {
    config(['app.demo_purge_enabled' => true]);
    $user = User::factory()->create();
    DB::table('orders')->insert([
        'id' => '01JTESTORDER0000000000000A',
        'order_number' => 'KH-TEST-1',
        'user_id' => $user->id,
        'checkout_intent_id' => 'intent-test-1',
        'delivery_address' => '{}',
        'delivery_state' => 'Delhi',
        'payment_method' => 'online',
        'items_mrp_total' => 50000,
        'discount_total' => 0,
        'grand_total' => 50000,
        'placed_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('payments')->insert([
        'id' => '01JTESTPAYMENT00000000000A',
        'order_id' => '01JTESTORDER0000000000000A',
        'gateway' => 'razorpay',
        'mode' => 'live',
        'gateway_order_id' => 'order_test_1',
        'amount_paise' => 50000,
        'status' => 'captured',
        'captured_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->artisan('demo:purge', ['--force' => true])
        ->expectsOutputToContain('payments captured in live mode')
        ->assertFailed();

    expect(User::count())->toBe(1)
        ->and(DB::table('orders')->count())->toBe(1);
});
