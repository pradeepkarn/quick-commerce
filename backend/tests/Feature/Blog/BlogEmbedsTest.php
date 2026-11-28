<?php

use App\Blog\Enums\BlogPostStatus;
use App\Blog\Models\BlogPost;
use App\Blog\Services\BlogEmbeds;
use App\Models\Admin;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Vertical;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;

beforeEach(function () {
    Artisan::call('permissions:sync');

    $this->rings = makeSearchableProduct(['title' => 'Rainbow Stacking Rings', 'selling_price' => 49900, 'mrp' => 69900]);
    $this->train = makeSearchableProduct(['title' => 'Wooden Pull Train', 'selling_price' => 89900, 'mrp' => 99900]);
    $this->ringsUpid = $this->rings->variants()->first()->upid;
    $this->trainUpid = $this->train->variants()->first()->upid;

    // Approved but nobody sells it now
    $this->unsold = Product::factory()->approved()->create(['title' => 'Retired Drum Kit']);
    $this->unsoldUpid = ProductVariant::factory()->approved()->create(['product_id' => $this->unsold->id])->upid;
});

function postWith(string $body, array $attributes = []): BlogPost
{
    $post = BlogPost::factory()->published()->create(['body' => $body, ...$attributes]);
    app(BlogEmbeds::class)->syncProducts($post);

    return $post;
}

test('a line of product codes shows live cards; codes in a sentence become links; dead codes vanish', function () {
    $vertical = Vertical::where('name', 'Smartphone')->firstOrFail();
    $category = Category::findOrFail($vertical->category_id);
    $inactive = Category::create(['name' => 'Old Stuff', 'is_active' => false]);

    $post = postWith(implode("\n\n", [
        '## Our picks',
        "[[product:{$this->ringsUpid}]]\n[[product:{$this->trainUpid}]]",
        "[[product:{$this->unsoldUpid}]]",
        '[[product:KHPNOTAREALONE]]',
        "The [[product:{$this->ringsUpid}]] suit babies. See all [[category:{$category->slug}]], all [[vertical:{$vertical->slug}]] and [[category:{$inactive->slug}]].",
    ]));

    $html = $this->get($post->url())->assertOk()->getContent();
    $body = substr($html, strpos($html, 'blog-body'), strpos($html, 'shop-this-post') - strpos($html, 'blog-body'));

    expect(substr_count($body, 'data-test="blog-product-embed"'))->toBe(1)
        ->and($body)->toContain('Rainbow Stacking Rings')->toContain('Wooden Pull Train')
        ->toContain('499')
        ->not->toContain('Retired Drum Kit')
        ->not->toContain('[[')
        ->toContain('<a href="'.route('product.show', ['slug' => $this->rings->slug, 'upid' => $this->ringsUpid]).'">Rainbow Stacking Rings</a>')
        ->toContain('<a href="'.route('products.index', ['category' => $category->slug]).'">'.e($category->name).'</a>')
        ->toContain('<a href="'.route('products.index', ['vertical' => $vertical->slug]).'">'.e($vertical->name).'</a>')
        ->not->toContain('Old Stuff');
});

test('cards always show the current price', function () {
    $post = postWith("[[product:{$this->ringsUpid}]]");
    $this->get($post->url())->assertSee('499');

    $this->rings->buyBoxListing->update(['selling_price' => 39900]);
    $this->get($post->url())->assertSee('399')->assertDontSee('499.00');
});

test('the post keeps a list of the products it names, and shows the ones on sale under it', function () {
    $post = postWith("[[product:{$this->trainUpid}]]\n\n[[product:{$this->unsoldUpid}]]\n\nAlso [[product:{$this->ringsUpid}]].");

    expect($post->products->pluck('id')->all())->toBe([$this->train->id, $this->unsold->id, $this->rings->id]);

    $html = $this->get($post->url())->getContent();
    $shop = substr($html, strpos($html, 'data-test="shop-this-post"'));
    expect($shop)->toContain('Wooden Pull Train')->toContain('Rainbow Stacking Rings')->not->toContain('Retired Drum Kit');

    // Edited body: the list follows
    $post->update(['body' => "[[product:{$this->ringsUpid}]]"]);
    app(BlogEmbeds::class)->syncProducts($post);
    expect($post->fresh()->products->pluck('id')->all())->toBe([$this->rings->id]);
});

test('product pages link to the published posts that feature them', function () {
    postWith("[[product:{$this->ringsUpid}]]", ['title' => 'Five toys every baby loves']);
    postWith("[[product:{$this->ringsUpid}]]", ['title' => 'Draft about rings', 'status' => BlogPostStatus::Draft]);
    postWith("[[product:{$this->trainUpid}]]", ['title' => 'All about trains']);

    $this->get(route('product.show', ['slug' => $this->rings->slug, 'upid' => $this->ringsUpid]))
        ->assertOk()
        ->assertSee('Featured in our blog')
        ->assertSee('Five toys every baby loves')
        ->assertDontSee('Draft about rings')
        ->assertDontSee('All about trains');
});

test('the editor finds products, categories and verticals to insert, and warns about codes that will not show', function () {
    $admin = Admin::factory()->superAdmin()->create();
    $vertical = Vertical::where('name', 'Smartphone')->firstOrFail();

    $editor = Livewire::actingAs($admin, 'admin')->test('pages::admin.blog.post-editor')
        ->set('pickerSearch', 'Stacking')
        ->assertSee('Rainbow Stacking Rings');
    expect(collect($editor->get('pickerResults'))->pluck('code')->all())->toBe(["[[product:{$this->ringsUpid}]]"]);

    // By UPID, and products not on sale are found but marked
    $editor->set('pickerSearch', $this->trainUpid);
    expect(collect($editor->get('pickerResults'))->pluck('title')->all())->toBe(['Wooden Pull Train']);
    $editor->set('pickerSearch', 'Drum')->assertSee('Not for sale right now');

    $editor->set('pickerType', 'vertical')->set('pickerSearch', 'Smart');
    expect(collect($editor->get('pickerResults'))->pluck('code')->all())->toBe(["[[vertical:{$vertical->slug}]]"]);

    $editor->set('body', "[[product:{$this->ringsUpid}]]\n\n[[product:{$this->unsoldUpid}]]\n\n[[product:KHPNOTAREALONE]]\n\n[[category:nope]]")
        ->assertSee('is not for sale right now')
        ->assertSee('does not match any product')
        ->assertSee('[[category:nope]] is not an active category');

    // Saving keeps the product list in step
    $editor->set('title', 'Picks for little ones')->call('save')->assertHasNoErrors();
    expect(BlogPost::sole()->products->pluck('id')->all())->toBe([$this->rings->id, $this->unsold->id]);
});

test('the admin preview shows the same cards', function () {
    $admin = Admin::factory()->superAdmin()->create();

    Livewire::actingAs($admin, 'admin')->test('pages::admin.blog.post-editor')
        ->set('body', "## Picks\n\n[[product:{$this->ringsUpid}]]")
        ->set('tab', 'preview')
        ->assertSeeHtml('data-test="blog-product-embed"')
        ->assertSee('Rainbow Stacking Rings');
});
