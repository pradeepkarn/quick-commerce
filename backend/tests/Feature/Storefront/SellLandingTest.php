<?php

use App\Enums\SellerStatus;
use App\Models\Admin;
use App\Models\SellerProfile;
use App\Models\User;

/*
| "Sell on Khilauna" (/sell): a page about selling here. Admins only until catalog.sell_page_public is on; then
| public and linked from the footer and the home page.
*/

// The tests below describe the public page; the admin-only mode has its own tests at the end
beforeEach(fn () => config(['catalog.sell_page_public' => true]));

test('anyone can open the sell page, and it sends them to the application', function () {
    $this->get(route('sell'))
        ->assertOk()
        ->assertSee('Sell your toys and baby products to parents across India')
        ->assertSee('Baby products')
        ->assertSee('Do toys need BIS certification?')
        ->assertSee('अपने खिलौने और बेबी प्रोडक्ट पूरे भारत में बेचें')
        ->assertSee('data-test="sell-cta"', false)
        ->assertSee(route('seller.apply'), false)
        ->assertSee('Start selling')
        ->assertSee('Weekly payouts to your bank')
        ->assertDontSee('Paid every Wednesday')
        ->assertSee('Do I need GST to apply?');
});

test('the page does not promise free selling', function () {
    $html = $this->get(route('sell'))->assertOk()->getContent();

    expect(strtolower(strip_tags($html)))
        ->not->toContain('0% commission')
        ->not->toContain('zero commission')
        ->not->toContain('free to sell');
});

test('it has its own title, description, canonical and FAQ structured data, and is in the sitemap', function () {
    config(['seo.indexing' => true]);

    $this->get(route('sell'))
        ->assertSee('<title>Sell Toys and Baby Products Online in India', false)
        ->assertSee('<link rel="canonical" href="'.route('sell').'"', false)
        ->assertSee('"@type":"FAQPage"', false);

    $this->get(route('sitemap.pages'))->assertSee(route('sell'), false);
});

test('the button fits the visitor: a pending applicant continues, an approved seller goes to the panel', function () {
    $pending = User::factory()->create();
    SellerProfile::factory()->create(['user_id' => $pending->id, 'status' => SellerStatus::Pending]);
    $this->actingAs($pending)->get(route('sell'))->assertSee('Continue your application');

    $approved = User::factory()->create();
    SellerProfile::factory()->create(['user_id' => $approved->id, 'status' => SellerStatus::Approved]);
    $this->actingAs($approved)->get(route('sell'))->assertSee('Go to your seller panel')->assertSee(route('seller.dashboard'), false);
});

test('the footer links to the sell page', function () {
    $this->get(route('sell'))->assertSee('href="'.route('sell').'"', false);
});

test('while not public, only signed-in admins can see it, as a noindex preview', function () {
    config(['catalog.sell_page_public' => false]);

    $this->get(route('sell'))->assertNotFound();
    $this->actingAs(User::factory()->create())->get(route('sell'))->assertNotFound();

    $this->actingAs(Admin::factory()->create(), 'admin')->get(route('sell'))
        ->assertOk()
        ->assertSee('data-test="sell-preview-note"', false)
        ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
});

test('while not public, links go to the application and the page is left out of the sitemap and llms.txt', function () {
    config(['catalog.sell_page_public' => false, 'seo.indexing' => true]);

    $this->get(route('home'))->assertDontSee('href="'.route('sell').'"', false);
    $this->get(route('sitemap.pages'))->assertDontSee(route('sell'), false);
    $this->get('/llms.txt')->assertDontSee(route('sell'), false);
});
