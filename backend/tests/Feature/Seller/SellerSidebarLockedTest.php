<?php

use App\Enums\SellerStatus;
use App\Fees\Models\FeeClosingSlab;
use App\Fees\Models\FeeCommissionSlab;
use App\Fees\Models\FeeSchedule;
use App\Fees\Models\FeeShippingSlab;
use App\Models\SellerProfile;
use App\Models\User;
use App\Shared\Enums\FeeScheduleStatus;
use App\Shared\Enums\ShippingZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('user with no seller profile sees start setting up status card with 0 percent progress and can access fee calculator', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('seller.fees.calculator'));

    $response->assertOk()
        ->assertSee('Start setting up your store — Step 1 of 5')
        ->assertSee('0%')
        ->assertSee('role="progressbar"', false)
        ->assertSee('aria-valuenow="0"', false)
        ->assertSee('Continue setup')
        ->assertSee(route('seller.apply'))
        ->assertSee('aria-disabled="true"', false)
        ->assertDontSee('href="'.route('seller.dashboard').'"', false)
        ->assertSee('href="'.route('seller.fees.calculator').'"', false)
        ->assertDontSee('Switch to customer');
});

test('pending seller sees under review status card without progress bar and locked items', function () {
    $user = User::factory()->create();
    SellerProfile::factory()->pending()->create(['user_id' => $user->id]);

    $response = $this->actingAs($user)->get(route('seller.fees.calculator'));

    $response->assertOk()
        ->assertSee('Under review')
        ->assertSee('Your application is being reviewed by our team')
        ->assertDontSee('role="progressbar"', false)
        ->assertSee('aria-disabled="true"', false)
        ->assertDontSee('href="'.route('seller.dashboard').'"', false);
});

test('rejected seller sees action needed status card with rejection reason and fix button', function () {
    $user = User::factory()->create();
    SellerProfile::factory()->rejected()->create([
        'user_id' => $user->id,
        'rejection_reason' => 'Invalid bank document provided. Please upload cancelled cheque.',
    ]);

    $response = $this->actingAs($user)->get(route('seller.fees.calculator'));

    $response->assertOk()
        ->assertSee('Action needed')
        ->assertSee('Invalid bank document provided. Please upload cancelled cheque.')
        ->assertSee('Fix & resubmit', false)
        ->assertSee(route('seller.apply'))
        ->assertSee('aria-disabled="true"', false);
});

test('single role switch button in topbar is accessible on account pages with dynamic label per state', function ($stateFactory, string $expectedDesktopLabel, string $expectedMobileLabel, string $expectedRouteName) {
    $user = User::factory()->create();
    $stateFactory($user);

    $response = $this->actingAs($user)->get(route('profile.edit'));

    $response->assertOk()
        ->assertSee('data-test="role-switch-button"', false)
        ->assertSee($expectedDesktopLabel)
        ->assertSee($expectedMobileLabel)
        ->assertSee('href="'.route($expectedRouteName).'"', false);
})->with([
    'no profile' => [
        fn (User $user) => null,
        'Become a seller',
        'Sell',
        'seller.apply',
    ],
    'draft' => [
        fn (User $user) => SellerProfile::factory()->draft()->create(['user_id' => $user->id]),
        'Seller Center',
        'Seller Center',
        'seller.apply',
    ],
    'pending' => [
        fn (User $user) => SellerProfile::factory()->pending()->create(['user_id' => $user->id]),
        'Seller Center',
        'Seller Center',
        'seller.apply',
    ],
    'rejected' => [
        fn (User $user) => SellerProfile::factory()->rejected()->create(['user_id' => $user->id]),
        'Seller Center',
        'Seller Center',
        'seller.apply',
    ],
    'suspended' => [
        fn (User $user) => SellerProfile::factory()->suspended()->create(['user_id' => $user->id]),
        'Seller Center',
        'Seller Center',
        'seller.apply',
    ],
    'approved' => [
        fn (User $user) => SellerProfile::factory()->approved()->create(['user_id' => $user->id]),
        'Switch to seller',
        'Seller',
        'seller.dashboard',
    ],
]);

test('account dropdown contains only user info and logout without duplicate switch buttons', function () {
    $user = User::factory()->create();
    SellerProfile::factory()->approved()->create(['user_id' => $user->id]);

    $response = $this->actingAs($user)->get(route('seller.dashboard'));

    $response->assertOk()
        ->assertSee($user->name)
        ->assertSee($user->email)
        ->assertSee('Log out')
        ->assertSee('data-test="logout-button"', false);

    $html = $response->getContent();
    preg_match('/<div\b[^>]*data-test="account-menu-dropdown"[^>]*>(.*?)<\/div>\s*<\/div>/is', $html, $matches);
    $dropdownHtml = $matches[1] ?? '';

    // No switch button or customer navigation inside account dropdown
    expect($dropdownHtml)->not->toContain('Switch to customer')
        ->and($dropdownHtml)->not->toContain('Switch to seller')
        ->and($dropdownHtml)->not->toContain('route(\'orders.index\')');
});

test('sidebars and mobile menus do not render duplicate switch buttons', function () {
    $sellerUser = User::factory()->create();
    SellerProfile::factory()->approved()->create(['user_id' => $sellerUser->id]);

    $sellerResponse = $this->actingAs($sellerUser)->get(route('seller.dashboard'));
    $sellerHtml = $sellerResponse->getContent();

    preg_match('/<aside\b[^>]*data-test="seller-sidebar"[^>]*>(.*?)<\/aside>/is', $sellerHtml, $sSidebar);
    preg_match('/<div\b[^>]*data-test="seller-mobile-menu"[^>]*>(.*?)<\/div>\s*<\/div>/is', $sellerHtml, $sMobile);

    expect($sSidebar[1] ?? '')->not->toContain('Switch to customer')
        ->and($sMobile[1] ?? '')->not->toContain('Switch to customer');

    $customerUser = User::factory()->create();
    $customerResponse = $this->actingAs($customerUser)->get(route('dashboard'));
    $customerHtml = $customerResponse->getContent();

    preg_match('/<aside\b[^>]*data-test="customer-sidebar"[^>]*>(.*?)<\/aside>/is', $customerHtml, $cSidebar);
    preg_match('/<div\b[^>]*data-test="customer-mobile-menu"[^>]*>(.*?)<\/div>\s*<\/div>/is', $customerHtml, $cMobile);

    expect($cSidebar[1] ?? '')->not->toContain('Become a seller')
        ->and($cSidebar[1] ?? '')->not->toContain('Seller Center')
        ->and($cSidebar[1] ?? '')->not->toContain('Switch to seller')
        ->and($cMobile[1] ?? '')->not->toContain('Become a seller')
        ->and($cMobile[1] ?? '')->not->toContain('Seller Center')
        ->and($cMobile[1] ?? '')->not->toContain('Switch to seller');
});

test('fee calculator works for draft seller with missing pickup pincode and PAN', function () {
    $schedule = FeeSchedule::create([
        'name' => 'Active Sched',
        'version' => 1,
        'status' => FeeScheduleStatus::Active,
        'effective_from' => now()->subDay(),
        'gst_rate' => 18.00,
        'tcs_rate' => 0.50,
        'tds_standard_rate' => 0.10,
        'tds_no_pan_rate' => 5.00,
        'default_weight_grams' => 500,
    ]);
    FeeCommissionSlab::create(['fee_schedule_id' => $schedule->id, 'min_price' => 0, 'max_price' => null, 'rate_bps' => 1000]);
    FeeClosingSlab::create(['fee_schedule_id' => $schedule->id, 'min_price' => 0, 'max_price' => null, 'fee_amount' => 2000]);
    FeeShippingSlab::create(['fee_schedule_id' => $schedule->id, 'min_weight_grams' => 0, 'max_weight_grams' => null, 'zone' => ShippingZone::National, 'fee_amount' => 5000, 'is_default' => true]);

    $user = User::factory()->create();
    $profile = SellerProfile::factory()->draft()->create([
        'user_id' => $user->id,
        'pan' => '',
        'pickup_postal_code' => '',
    ]);

    Livewire::actingAs($user)
        ->test('pages::seller.fee-calculator')
        ->assertSet('hasAssumptions', true)
        ->assertSet('zone', 'national')
        ->assertSet('hasPan', true)
        ->assertHasNoErrors()
        ->assertSee('Preview Assumptions Applied')
        ->assertSee('National shipping zone')
        ->assertSee('Net Bank Payout');
});

test('fee calculator works for user with no seller profile yet', function () {
    $schedule = FeeSchedule::create([
        'name' => 'Active Sched',
        'version' => 1,
        'status' => FeeScheduleStatus::Active,
        'effective_from' => now()->subDay(),
        'gst_rate' => 18.00,
        'tcs_rate' => 0.50,
        'tds_standard_rate' => 0.10,
        'tds_no_pan_rate' => 5.00,
        'default_weight_grams' => 500,
    ]);
    FeeCommissionSlab::create(['fee_schedule_id' => $schedule->id, 'min_price' => 0, 'max_price' => null, 'rate_bps' => 1000]);
    FeeClosingSlab::create(['fee_schedule_id' => $schedule->id, 'min_price' => 0, 'max_price' => null, 'fee_amount' => 2000]);
    FeeShippingSlab::create(['fee_schedule_id' => $schedule->id, 'min_weight_grams' => 0, 'max_weight_grams' => null, 'zone' => ShippingZone::National, 'fee_amount' => 5000, 'is_default' => true]);

    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::seller.fee-calculator')
        ->assertSet('hasAssumptions', true)
        ->assertSet('zone', 'national')
        ->assertSet('hasPan', true)
        ->assertHasNoErrors()
        ->assertSee('Preview Assumptions Applied')
        ->assertSee('National shipping zone')
        ->assertSee('Net Bank Payout');
});

test('rendered menu links in sidebar and dropdown return 200 and never redirect across all states', function ($stateFactory) {
    $schedule = FeeSchedule::create([
        'name' => 'Active Sched',
        'version' => 1,
        'status' => FeeScheduleStatus::Active,
        'effective_from' => now()->subDay(),
        'gst_rate' => 18.00,
        'tcs_rate' => 0.50,
        'tds_standard_rate' => 0.10,
        'tds_no_pan_rate' => 5.00,
        'default_weight_grams' => 500,
    ]);
    FeeCommissionSlab::create(['fee_schedule_id' => $schedule->id, 'min_price' => 0, 'max_price' => null, 'rate_bps' => 1000]);
    FeeClosingSlab::create(['fee_schedule_id' => $schedule->id, 'min_price' => 0, 'max_price' => null, 'fee_amount' => 2000]);
    FeeShippingSlab::create(['fee_schedule_id' => $schedule->id, 'min_weight_grams' => 0, 'max_weight_grams' => null, 'zone' => ShippingZone::National, 'fee_amount' => 5000, 'is_default' => true]);

    $user = User::factory()->create();
    $profile = $stateFactory($user);

    $extractHrefs = function (string $containerHtml): array {
        preg_match_all('/<a\b[^>]*href=["\']([^"\']+)["\']/i', $containerHtml, $matches);

        return array_unique($matches[1] ?? []);
    };

    // 1. Verify the account pages' links (/dashboard itself only redirects to the right panel)
    $customerResponse = $this->actingAs($user)->get(route('profile.edit'));
    $customerResponse->assertOk();
    $customerHtml = $customerResponse->getContent();

    preg_match('/<aside\b[^>]*data-test="customer-sidebar"[^>]*>(.*?)<\/aside>/is', $customerHtml, $cSidebarMatches);
    $cSidebarLinks = $extractHrefs($cSidebarMatches[1] ?? '');

    preg_match('/<div\b[^>]*data-test="customer-mobile-menu"[^>]*>(.*?)<\/div>\s*<\/div>/is', $customerHtml, $cMobileMatches);
    $cMobileLinks = $extractHrefs($cMobileMatches[1] ?? '');

    preg_match('/<div\b[^>]*data-test="account-menu-dropdown"[^>]*>(.*?)<\/div>\s*<\/div>/is', $customerHtml, $cDropdownMatches);
    $cDropdownLinks = $extractHrefs($cDropdownMatches[1] ?? '');

    preg_match('/<a\b[^>]*data-test="role-switch-button"[^>]*>/is', $customerHtml, $cSwitchTagMatch);
    preg_match('/href=["\']([^"\']+)["\']/i', $cSwitchTagMatch[0] ?? '', $cSwitchHrefMatch);
    $cSwitchLink = $cSwitchHrefMatch[1] ?? null;

    expect($cSidebarLinks)->not->toBeEmpty()
        ->and($cSwitchLink)->not->toBeNull();

    $allCustomerLinks = array_diff(array_unique(array_filter(array_merge($cSidebarLinks, $cMobileLinks, $cDropdownLinks, [$cSwitchLink]))), [route('dashboard')]);
    foreach ($allCustomerLinks as $url) {
        $linkResponse = $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get($url);

        $linkResponse->assertOk();
    }

    // 2. Verify Seller Area links
    $sellerUrl = ($profile?->status === SellerStatus::Approved) ? route('seller.dashboard') : route('seller.fees.calculator');
    $sellerResponse = $this->actingAs($user)->get($sellerUrl);
    $sellerResponse->assertOk();
    $sellerHtml = $sellerResponse->getContent();

    preg_match('/<aside\b[^>]*data-test="seller-sidebar"[^>]*>(.*?)<\/aside>/is', $sellerHtml, $sSidebarMatches);
    $sSidebarLinks = $extractHrefs($sSidebarMatches[1] ?? '');

    preg_match('/<div\b[^>]*data-test="seller-mobile-menu"[^>]*>(.*?)<\/div>\s*<\/div>/is', $sellerHtml, $sMobileMatches);
    $sMobileLinks = $extractHrefs($sMobileMatches[1] ?? '');

    preg_match('/<div\b[^>]*data-test="account-menu-dropdown"[^>]*>(.*?)<\/div>\s*<\/div>/is', $sellerHtml, $sDropdownMatches);
    $sDropdownLinks = $extractHrefs($sDropdownMatches[1] ?? '');

    preg_match('/<a\b[^>]*data-test="role-switch-button"[^>]*>/is', $sellerHtml, $sSwitchTagMatch);
    preg_match('/href=["\']([^"\']+)["\']/i', $sSwitchTagMatch[0] ?? '', $sSwitchHrefMatch);
    $sSwitchLink = $sSwitchHrefMatch[1] ?? null;

    expect($sSidebarLinks)->not->toBeEmpty()
        ->and($sSwitchLink)->toBeNull(); // sellers have no customer area on the web to switch to

    $allSellerLinks = array_unique(array_filter(array_merge($sSidebarLinks, $sMobileLinks, $sDropdownLinks, [$sSwitchLink])));
    foreach ($allSellerLinks as $url) {
        $linkResponse = $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get($url);

        $linkResponse->assertOk();
    }
})->with([
    'no profile' => fn () => function (User $user) {
        return null;
    },
    'draft' => fn () => function (User $user) {
        return SellerProfile::factory()->draft()->create(['user_id' => $user->id]);
    },
    'pending' => fn () => function (User $user) {
        return SellerProfile::factory()->pending()->create(['user_id' => $user->id]);
    },
    'rejected' => fn () => function (User $user) {
        return SellerProfile::factory()->rejected()->create(['user_id' => $user->id]);
    },
    'suspended' => fn () => function (User $user) {
        return SellerProfile::factory()->suspended()->create(['user_id' => $user->id]);
    },
    'approved' => fn () => function (User $user) {
        return SellerProfile::factory()->approved()->create(['user_id' => $user->id]);
    },
]);
