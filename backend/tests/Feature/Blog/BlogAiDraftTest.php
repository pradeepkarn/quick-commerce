<?php

use App\Ai\Models\AiRequest;
use App\Blog\Enums\BlogPostStatus;
use App\Blog\Models\BlogPost;
use App\Enums\ProductImageStatus;
use App\Models\Admin;
use App\Models\Category;
use App\Models\ProductImage;
use App\Models\Vertical;
use App\Support\AdminPermissions;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Artisan::call('permissions:sync');
    Storage::fake('public');
    Http::preventStrayRequests();
    config(['ai.provider' => 'claude', 'ai.api_key' => 'test-key', 'ai.model' => null]);

    $this->rings = makeSearchableProduct(['title' => 'Rainbow Stacking Rings', 'vertical' => 'Stacking Toys', 'category' => 'Toys', 'highlights' => ['Seven rings', 'Wooden peg']]);
    $this->tower = makeSearchableProduct(['title' => 'Stacking Cups Tower', 'vertical' => 'Stacking Toys', 'category' => 'Toys']);
    $this->ringsUpid = $this->rings->variants()->first()->upid;
    $this->towerUpid = $this->tower->variants()->first()->upid;
    $this->vertical = Vertical::where('name', 'Stacking Toys')->firstOrFail();

    $this->admin = Admin::factory()->superAdmin()->create();
});

function aiDraftAnswer(string $body, array $extra = []): array
{
    return ['content' => [['type' => 'text', 'text' => json_encode([
        'title' => 'How to choose stacking toys',
        'excerpt' => 'Stacking toys build hand skills. Prices start at just Rs. 199.',
        'body' => $body,
        'tags' => ['Stacking toys', 'Buying guides', 'Best toys ever'],
        'seo_title' => 'Stacking toys: a buying guide',
        'seo_description' => 'What to look for in stacking toys, with picks from our shop.',
        ...$extra,
    ])]], 'stop_reason' => 'end_turn'];
}

function aiDraftPage(): Testable
{
    return Livewire::actingAs(test()->admin, 'admin')->test('pages::admin.blog.ai-draft');
}

test('a vertical buying guide is drafted from our facts, cleaned, and saved as a draft', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(aiDraftAnswer(implode("\n\n", [
        '# Why stacking toys',
        'Stacking helps hand-eye skills. They are BIS certified and safe for babies. Little ones love the bright colours.',
        'The rings sell for ₹499 this week.',
        "Browse all [[vertical:{$this->vertical->slug}]] or [[category:made-up]].",
        '## Our picks',
        'Seven wooden rings on a peg.',
        "[[product:{$this->ringsUpid}]]\n[[product:{$this->towerUpid}]]\n[[product:KHPINVENTED999]]",
        '- Easy to grip',
        '- Suits kids aged 3+',
    ])))]);

    $page = aiDraftPage()
        ->set('subject', 'vertical')
        ->set('search', 'Stacking')
        ->assertSee('Stacking Toys')
        ->call('choose', $this->vertical->id, 'Stacking Toys')
        ->set('length', 'short')
        ->set('notes', 'first birthday gifts')
        ->call('write')
        ->assertHasNoErrors();

    $post = BlogPost::sole();
    $page->assertRedirect(route('admin.blog.edit', $post));

    expect($post->status)->toBe(BlogPostStatus::Draft)
        ->and($post->author_admin_id)->toBe($this->admin->id)
        ->and($post->title)->toBe('How to choose stacking toys')
        ->and($post->excerpt)->toBe('Stacking toys build hand skills.')
        ->and($post->seo_title)->toBe('Stacking toys: a buying guide')
        ->and($post->tags->pluck('name')->all())->toBe(['Buying guides', 'Stacking toys'])
        ->and($post->body)->toStartWith('## Why stacking toys')
        ->toContain('Little ones love the bright colours.')
        ->not->toContain('BIS')
        ->not->toContain('₹499')
        ->toContain("[[vertical:{$this->vertical->slug}]]")
        ->not->toContain('[[category:made-up]]')
        ->toContain("[[product:{$this->ringsUpid}]]\n[[product:{$this->towerUpid}]]")
        ->not->toContain('KHPINVENTED999')
        ->toContain('- Easy to grip')
        ->not->toContain('aged 3+')
        ->and($post->products->pluck('id')->sort()->values()->all())->toBe(collect([$this->rings->id, $this->tower->id])->sort()->values()->all());

    Http::assertSent(function (Request $request) {
        $content = $request->data()['messages'][0]['content'];
        $prompt = collect($content)->firstWhere('type', 'text')['text'];

        return collect($content)->where('type', 'image')->isEmpty()
            && str_contains($prompt, "Code: [[product:{$this->ringsUpid}]]")
            && str_contains($prompt, 'Highlights: Seven rings; Wooden peg')
            && str_contains($prompt, 'Notes from our team: first birthday gifts')
            && str_contains($prompt, 'about 450 words');
    });

    expect(AiRequest::sole())
        ->admin_id->toBe($this->admin->id)
        ->seller_profile_id->toBeNull()
        ->feature->toBe(AiRequest::FEATURE_BLOG_DRAFT)
        ->status->toBe(AiRequest::SUCCEEDED);
});

test('a product spotlight sends its photo, and a draft without product codes gets the products listed at the end', function () {
    Storage::disk('public')->put('product-images/rings.jpg', UploadedFile::fake()->image('rings.jpg', 800, 800)->getContent());
    ProductImage::create(['product_id' => $this->rings->id, 'path' => 'product-images/rings.jpg', 'sort_order' => 0, 'is_primary' => true, 'status' => ProductImageStatus::Live]);
    Http::fake(['api.anthropic.com/*' => Http::response(aiDraftAnswer("## A first toy\n\nSeven colourful rings that come off and go back on a wooden peg, again and again."))]);

    aiDraftPage()->set('subject', 'product')->call('choose', $this->rings->id, 'Rainbow Stacking Rings')->call('write')->assertHasNoErrors();

    expect(BlogPost::sole()->body)->toEndWith("## Picks from the shop\n\n[[product:{$this->ringsUpid}]]");
    Http::assertSent(fn (Request $r) => collect($r->data()['messages'][0]['content'])->where('type', 'image')->count() === 1);
});

test('a category post can link the category and its verticals', function () {
    $category = Category::where('name', 'Toys')->firstOrFail();
    Http::fake(['api.anthropic.com/*' => Http::response(aiDraftAnswer("## Gift ideas\n\nSee all [[category:{$category->slug}]] and [[vertical:{$this->vertical->slug}]] for more ideas to try.\n\n[[product:{$this->ringsUpid}]]"))]);

    aiDraftPage()->set('subject', 'category')->call('choose', $category->id, 'Toys')->call('write')->assertHasNoErrors();

    expect(BlogPost::sole()->body)->toContain("[[category:{$category->slug}]]")->toContain("[[vertical:{$this->vertical->slug}]]");
    Http::assertSent(fn (Request $r) => str_contains(collect($r->data()['messages'][0]['content'])->firstWhere('type', 'text')['text'], "[[category:{$category->slug}]] (Toys)"));
});

test('AI drafts need the permission, AI set up and room in the daily limit; failures leave nothing behind', function () {
    // Without blog.ai the page is closed
    $writer = Admin::factory()->create();
    $role = Role::findOrCreate('Blog writer only', 'admin');
    $role->syncPermissions([AdminPermissions::BLOG_VIEW, AdminPermissions::BLOG_MANAGE]);
    $writer->assignRole($role);
    $this->actingAs($writer, 'admin')->get(route('admin.blog.ai'))->assertForbidden();
    $this->actingAs($writer, 'admin')->get(route('admin.blog.index'))->assertDontSee('Write with AI');

    // Not set up: refused before anything is sent
    config(['ai.api_key' => null]);
    aiDraftPage()->assertSee('AI is not set up on this site')->call('choose', $this->vertical->id, 'Stacking Toys')->call('write')->assertHasErrors('ai');
    Http::assertNothingSent();

    // The provider fails: logged, no post
    config(['ai.api_key' => 'test-key']);
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'overloaded']], 529)]);
    aiDraftPage()->call('choose', $this->vertical->id, 'Stacking Toys')->call('write')->assertHasErrors('ai');
    expect(BlogPost::count())->toBe(0)
        ->and(AiRequest::sole()->status)->toBe(AiRequest::FAILED);

    // Daily limit for staff
    config(['ai.staff_daily_limit' => 0]);
    aiDraftPage()->assertSee('used all your AI drafts for today');
});

test('a product that is not for sale cannot be the subject', function () {
    $this->rings->update(['buy_box_listing_id' => null]);

    aiDraftPage()->set('subject', 'product')->call('choose', $this->rings->id, 'Rainbow Stacking Rings')->call('write')
        ->assertHasErrors('ai')
        ->assertSee('not for sale right now');
    Http::assertNothingSent();
});

test('the AI is asked to write like a person: easy words, short sentences, no AI phrases', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(aiDraftAnswer(implode("\n\n", [
        '## Why stacking toys',
        'They help small hands learn to grip. Your child picks up a ring, looks at it and puts it back on the peg.',
        '## Our picks',
        'Seven wooden rings on a peg.',
        "[[product:{$this->ringsUpid}]]",
        'Cups that stack into a tall tower and nest away after play.',
        "[[product:{$this->towerUpid}]]",
    ])))]);

    aiDraftPage()
        ->set('subject', 'vertical')
        ->set('search', 'Stacking')
        ->call('choose', $this->vertical->id, 'Stacking Toys')
        ->set('length', 'short')
        ->call('write')
        ->assertHasNoErrors();

    Http::assertSent(function (Request $request) {
        $sent = json_encode($request->data());

        return str_contains($sent, 'easy, everyday words')
            && str_contains($sent, 'most under 15 words')
            && str_contains($sent, 'Never use these words or phrases: delve')
            && str_contains($sent, 'No \"In conclusion\"');
    });
});
