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

test('demo:purge refuses once an app order has been paid in live mode, even when switched on', function () {
    config(['app.demo_purge_enabled' => true]);
    $order = appTestOrder(User::factory()->create());
    $order->transactions()->create([
        'type' => 'charge', 'gateway' => 'razorpay', 'status' => 'captured', 'amount' => 50000,
        'gateway_order_id' => 'order_test_1', 'gateway_payment_id' => 'pay_test_1', 'meta' => ['payment_method' => 'upi', 'mode' => 'live'],
    ]);
    $users = User::count();

    $this->artisan('demo:purge', ['--force' => true])
        ->expectsOutputToContain('app orders paid in live mode')
        ->assertFailed();

    expect(User::count())->toBe($users)
        ->and(DB::table('customer_orders')->count())->toBe(1);
});
