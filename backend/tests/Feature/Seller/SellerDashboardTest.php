<?php

use App\Models\SellerProfile;
use App\Models\User;
use Livewire\Livewire;

test('non sellers visiting seller dashboard are redirected to onboarding', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('seller.dashboard'));

    $response->assertRedirect(route('seller.apply'));
});

test('pending or suspended sellers visiting seller dashboard are redirected to onboarding', function () {
    $userPending = User::factory()->create();
    SellerProfile::factory()->pending()->create(['user_id' => $userPending->id]);

    $this->actingAs($userPending)->get(route('seller.dashboard'))
        ->assertRedirect(route('seller.apply'));

    $userSuspended = User::factory()->create();
    SellerProfile::factory()->suspended()->create(['user_id' => $userSuspended->id]);

    $this->actingAs($userSuspended)->get(route('seller.dashboard'))
        ->assertRedirect(route('seller.apply'));
});

test('approved seller can view seller dashboard overview', function () {
    $user = User::factory()->create();
    $profile = SellerProfile::factory()->approved()->create([
        'user_id' => $user->id,
        'store_name' => 'Mega Toy Mart',
    ]);

    $response = $this->actingAs($user)->get(route('seller.dashboard'));

    $response->assertOk()
        ->assertSee('Mega Toy Mart')
        ->assertSee('Store Active and Approved')
        ->assertSee('Switch to customer');
});

test('approved seller can edit store profile; slug, PAN and pickup address stay locked', function () {
    $user = User::factory()->create();
    $profile = SellerProfile::factory()->approved()->create([
        'user_id' => $user->id,
        'store_name' => 'Original Toys',
        'store_slug' => 'original-slug',
        'pan' => 'ABCDE1234F',
        'pickup_address_line1' => '12 Market Road',
    ]);

    Livewire::actingAs($user)
        ->test('pages::seller.profile')
        ->assertSeeHtml('data-test="business-locked"')
        ->assertDontSeeHtml('data-test="save-business-details"')
        ->set('store_name', 'Updated Toys')
        ->set('store_slug', 'attempted-new-slug')
        ->call('updateStoreProfile')
        ->assertHasNoErrors()
        ->set('biz.pan', 'PQRST6789K')
        ->set('biz.pickup_address_line1', '99 New Street')
        ->call('saveBusinessDetails')
        ->assertHasErrors('biz.legal_name');

    $fresh = $profile->fresh();
    expect($fresh->store_name)->toBe('Updated Toys')
        ->and($fresh->store_slug)->toBe('original-slug')
        ->and($fresh->pan)->toBe('ABCDE1234F')
        ->and($fresh->pickup_address_line1)->toBe('12 Market Road');
});

test('the payout settings page shows the bank account masked and explains how to change it', function () {
    $user = User::factory()->create();
    SellerProfile::factory()->approved()->create([
        'user_id' => $user->id,
        'bank_account_number' => '123456789012',
        'ifsc' => 'HDFC0001111',
        'bank_updated_at' => null,
    ]);

    Livewire::actingAs($user)
        ->test('pages::seller.settings')
        ->assertSee('•••• 9012')
        ->assertSee('HDFC0001111')
        ->assertDontSee('123456789012')
        ->assertSeeHtml('data-test="bank-edit-locked"')
        ->assertDontSeeHtml('data-test="bank-pending-check"');
});

test('dashboard navigation displays switch links according to role', function () {
    $customer = User::factory()->create();

    $response = $this->actingAs($customer)->get(route('dashboard'));
    $response->assertOk()
        ->assertSee('Become a seller');

    $seller = User::factory()->create();
    SellerProfile::factory()->approved()->create(['user_id' => $seller->id]);

    $response2 = $this->actingAs($seller)->get(route('dashboard'));
    $response2->assertOk()
        ->assertSee('Switch to seller');
});
