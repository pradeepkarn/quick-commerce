<?php

use App\Models\Category;

it('browses active categories and returns priced product cards from their descendants', function () {
    config(['catalog.declarations_required_from' => null]);
    $root = Category::create(['name' => 'Shop']);
    $product = makeSearchableProduct();
    $leaf = $product->vertical->category;
    $leaf->update(['parent_id' => $root->id]);
    $hidden = Category::create(['name' => 'Hidden', 'parent_id' => $root->id, 'is_active' => false]);
    $base = '/api/v1/customer/categories';
    $this->getJson($base)->assertUnprocessable();
    $this->withHeader('X-Store-Id', $product->variants()->firstOrFail()->listings()->firstOrFail()->store_id)->getJson($base)->assertOk()
        ->assertJsonPath('data.0.children.0.id', (string) $leaf->id)->assertJsonMissing(['name' => $hidden->name]);
    $this->getJson("$base/{$root->id}/products?sort=price_asc&subCategoryId={$leaf->id}")
        ->assertOk()->assertJsonPath('data.0.id', (string) $product->id)
        ->assertJsonPath('data.0.defaultVariant.price', 120000)->assertJsonPath('nextCursor', null);
    $this->getJson("$base/{$hidden->id}/products")->assertNotFound();
    $this->getJson("$base/{$root->id}/products?cursor=bad")->assertUnprocessable();
});
