<?php

use App\Search\Services\SuggestService;
use Illuminate\Support\Facades\Blade;

/**
 * The small "Personalise" badge on products made with the customer's names, date or photo, wherever products show.
 */
beforeEach(function () {
    $this->personal = makeSearchableProduct(['title' => 'Couple Photo Night Lamp']);
    $this->personal->forceFill(['personalisation' => ['fields' => [['key' => 'photo', 'label' => 'Your photo', 'type' => 'photo', 'required' => true]]]])->save();
    $this->plain = makeSearchableProduct(['title' => 'Plain Moon Lamp']);
});

test('the product card shows the badge only on personalised products', function () {
    $personal = Blade::render('<x-product-card :product="$p" />', ['p' => $this->personal->fresh(['brand', 'images', 'buyBoxListing.sellerProfile', 'buyBoxListing.variant'])]);
    $plain = Blade::render('<x-product-card :product="$p" />', ['p' => $this->plain->fresh(['brand', 'images', 'buyBoxListing.sellerProfile', 'buyBoxListing.variant'])]);

    expect($personal)->toContain('data-test="personalise-badge"')->toContain('Personalise')
        ->and($plain)->not->toContain('data-test="personalise-badge"');
});

test('the shop list and the product page show it', function () {
    $list = $this->get(route('products.index'))->assertOk()->getContent();
    expect(substr_count($list, 'data-test="personalise-badge"'))->toBe(1);

    $this->get(route('product.show', ['slug' => $this->personal->slug, 'upid' => $this->personal->variants()->value('upid')]))
        ->assertOk()->assertSeeHtml('data-test="personalise-badge"');
    $this->get(route('product.show', ['slug' => $this->plain->slug, 'upid' => $this->plain->variants()->value('upid')]))
        ->assertOk()->assertDontSeeHtml('data-test="personalise-badge"');

    expect($this->personal->isPersonalised())->toBeTrue()
        ->and($this->plain->isPersonalised())->toBeFalse();
});

test('search suggestions say which products are personalised', function () {
    $method = new ReflectionMethod(SuggestService::class, 'products');
    $rows = collect($method->invoke(app(SuggestService::class), [$this->personal->id, $this->plain->id]))->keyBy('id');

    expect($rows[$this->personal->id]['personalised'])->toBeTrue()
        ->and($rows[$this->plain->id]['personalised'])->toBeFalse();
});
