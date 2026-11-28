<?php

use App\Catalog\Services\HomeFocus;
use App\Content\Models\ContentMedia;
use App\Content\Models\PersonalisedPageSetting;
use App\Models\Admin;
use App\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * The "Personalised LED acrylic lamps" story page (/personalised-led-lamps).
 */
function personalisedLamp(string $title, array $fields): Product
{
    $product = makeSearchableProduct(['title' => $title]);
    $product->forceFill(['personalisation' => ['fields' => $fields]])->save();

    return $product->fresh();
}

beforeEach(function () {
    Cache::forget(HomeFocus::CACHE_KEY);
});

test('the page tells the story and shows the personalised lamps on sale, with their live counts', function () {
    $couple = personalisedLamp('Personalised Couple Photo LED Lamp – Warm White, 16 cm', [
        ['key' => 'names', 'label' => 'Names', 'type' => 'text', 'required' => true, 'max' => 40],
        ['key' => 'photo', 'label' => 'Your photo', 'type' => 'photo', 'required' => true],
    ]);
    personalisedLamp('Personalised Anniversary Date LED Lamp – Warm White, 9 cm', [
        ['key' => 'names', 'label' => 'Names', 'type' => 'text', 'required' => true, 'max' => 40],
        ['key' => 'date', 'label' => 'Date', 'type' => 'date', 'required' => true],
    ]);
    makeSearchableProduct(['title' => 'Ganesha 3D Illusion LED Lamp – Warm White, 13 cm']);
    makeSearchableProduct(['title' => 'Wooden Stacking Toy']);

    $html = $this->get(route('personalised-lamps'))->assertOk()
        ->assertSee('Your moment,', false)
        ->assertSee('What is a personalised acrylic lamp?')
        ->assertSee('How your photo becomes line art')
        ->assertSee('Personalised Couple Photo LED Lamp')
        ->assertSee('Personalised Anniversary Date LED Lamp')
        ->assertDontSee('Ganesha 3D Illusion')
        ->assertDontSee('Wooden Stacking Toy')
        ->assertSeeHtml('data-test="hero-facts"')
        ->getContent();

    // Live numbers: 2 designs, 1 takes a photo, sizes from the lamps on sale (9 to 16 cm)
    expect($html)->toMatch('/Designs to personalise<\/dt><dd[^>]*>2</')
        ->and($html)->toMatch('/Take your photo<\/dt><dd[^>]*>1</')
        ->and($html)->toContain('9–16 cm')
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain(route('product.show', ['slug' => $couple->slug, 'upid' => $couple->variants()->value('upid')]));
});

test('it is ready for search engines: indexable, canonical, FAQ, breadcrumbs and the list of designs', function () {
    $couple = personalisedLamp('Personalised Couple Photo LED Lamp – Warm White, 16 cm', [
        ['key' => 'photo', 'label' => 'Your photo', 'type' => 'photo', 'required' => true],
    ]);

    $html = $this->get(route('personalised-lamps'))->assertOk()->getContent();

    expect($html)->toContain('<link rel="canonical" href="'.route('personalised-lamps').'"')
        ->and($html)->toContain('index, follow')
        ->and($html)->not->toContain('noindex')
        ->and($html)->toContain('<title>Personalised LED Photo Lamps with Names - '.brand_name().'</title>');

    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
    $types = collect($m[1])->map(fn ($json) => json_decode($json, true))->keyBy('@type');
    expect($types->keys()->all())->toContain('FAQPage', 'BreadcrumbList', 'ItemList')
        ->and($types['FAQPage']['mainEntity'][0]['name'])->toBe('What can I put on a personalised lamp?')
        ->and($types['ItemList']['itemListElement'][0]['url'])->toBe(route('product.show', ['slug' => $couple->slug, 'upid' => $couple->variants()->value('upid')]));
});

test('it is in the sitemap and linked from the product page of a personalised lamp', function () {
    $couple = personalisedLamp('Personalised Couple Photo LED Lamp – Warm White, 16 cm', [
        ['key' => 'names', 'label' => 'Names', 'type' => 'text', 'required' => true, 'max' => 40],
    ]);
    Cache::forget('sitemap.pages');

    $this->get(route('sitemap.pages'))->assertOk()->assertSee(route('personalised-lamps'), false);

    $this->get(route('product.show', ['slug' => $couple->slug, 'upid' => $couple->variants()->value('upid')]))
        ->assertOk()
        ->assertSee(route('personalised-lamps'), false);
});

test('with nothing personalised on sale the page still explains, without an empty list', function () {
    $this->get(route('personalised-lamps'))->assertOk()
        ->assertSee('How it works')
        ->assertDontSeeHtml('data-test="personalised-designs"')
        ->assertDontSeeHtml('data-test="hero-facts"');
});

test('baby and kids lamps lead the page by default; the admin can switch to all lamps, newest first', function () {
    $baby = personalisedLamp('Personalised Baby Photo LED Lamp – Warm White, 13 cm', [
        ['key' => 'photo', 'label' => 'Baby Photo', 'type' => 'photo', 'required' => true],
    ]);
    $couple = personalisedLamp('Personalised Couple Photo LED Lamp – Warm White, 16 cm', [
        ['key' => 'photo', 'label' => 'Your photo', 'type' => 'photo', 'required' => true],
    ]);

    $html = $this->get(route('personalised-lamps'))->assertOk()->getContent();
    expect(strpos($html, 'Personalised Baby Photo LED Lamp'))->toBeLessThan(strpos($html, 'Personalised Couple Photo LED Lamp'));

    PersonalisedPageSetting::query()->create(['focus' => 'all', 'images' => []]);
    $html = $this->get(route('personalised-lamps'))->assertOk()->getContent();
    expect(strpos($html, 'Personalised Couple Photo LED Lamp'))->toBeLessThan(strpos($html, 'Personalised Baby Photo LED Lamp'))
        ->and($couple->id)->toBeGreaterThan($baby->id);
});

test('an admin sets a picture for a slot from an upload or the media library, and can go back to a lamp photo', function () {
    Storage::fake('public');
    $admin = Admin::factory()->superAdmin()->create();
    personalisedLamp('Personalised Baby Photo LED Lamp – Warm White, 13 cm', [
        ['key' => 'photo', 'label' => 'Baby Photo', 'type' => 'photo', 'required' => true],
    ]);

    $this->actingAs($admin, 'admin')->get(route('admin.pages.personalised'))->assertOk()->assertSee('Personalised lamps page');

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.content.personalised-page')
        ->call('openPicker', 'hero')
        ->set('upload', UploadedFile::fake()->image('baby-lamp.jpg', 1200, 800))
        ->set('altText', 'Baby photo lamp glowing by a cot')
        ->call('uploadAndChoose')
        ->assertHasNoErrors()
        ->assertSet('pickingSlot', null);

    $media = ContentMedia::sole();
    expect(PersonalisedPageSetting::current()->mediaIdFor('hero'))->toBe($media->id);

    $html = $this->get(route('personalised-lamps'))->assertOk()->getContent();
    expect($html)->toContain(e($media->webpUrl() ?? $media->url()))
        ->and($html)->toContain('<meta property="og:image" content="'.e($media->webpUrl() ?? $media->url()).'"');

    // The same picture chosen from the library for a gift tile
    $page->call('openPicker', 'gift_baby')->call('choose', $media->id);
    expect(PersonalisedPageSetting::current()->mediaIdFor('gift_baby'))->toBe($media->id);

    $page->call('useAutomatic', 'hero');
    expect(PersonalisedPageSetting::current()->mediaIdFor('hero'))->toBeNull()
        ->and(PersonalisedPageSetting::current()->mediaIdFor('gift_baby'))->toBe($media->id);

    $page->set('focus', 'all');
    expect(PersonalisedPageSetting::current()->focus)->toBe('all');
});

test('only admins who manage pages can change the personalised lamps page', function () {
    $admin = Admin::factory()->create();

    $this->actingAs($admin, 'admin')->get(route('admin.pages.personalised'))->assertForbidden();
});
