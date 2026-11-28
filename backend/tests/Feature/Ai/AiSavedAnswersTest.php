<?php

use App\Ai\Jobs\WriteBlogDraftJob;
use App\Ai\Jobs\WriteProductCopyJob;
use App\Ai\Models\AiRequest;
use App\Blog\Models\BlogPost;
use App\Enums\AttributeType;
use App\Enums\BrandStatus;
use App\Enums\SellerStatus;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Category;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Models\VerticalAttribute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| Every AI answer is saved in ai_requests. One that never reached anyone (it came back after the page stopped
| waiting) answers the same question again for free. Blog drafts are written in the background too. All AI answers
| here are faked; no real AI is called.
*/

beforeEach(function () {
    config([
        'ai.provider' => 'claude', 'ai.api_key' => 'test-key', 'ai.model' => null,
        'ai.queue_connection' => 'database', 'ai.queue' => 'ai', 'ai.background_timeout' => 150,
    ]);
    Http::preventStrayRequests();
    Queue::fake();
});

function savedAnswerSeller(): array
{
    $brand = Brand::create(['name' => 'Generic', 'slug' => 'generic', 'status' => BrandStatus::Approved]);
    $category = Category::create(['name' => 'Toys']);
    $vertical = Vertical::create(['category_id' => $category->id, 'name' => 'Stacking Toys', 'hsn_code' => '9503', 'gst_rate' => 12.0]);
    VerticalAttribute::create([
        'vertical_id' => $vertical->id, 'name' => 'Material', 'code' => 'material', 'type' => AttributeType::Select, 'is_variant' => false,
        'options' => [['label' => 'Wood', 'value' => 'wood', 'is_active' => true]],
    ]);
    $user = User::factory()->create();
    SellerProfile::factory()->create(['user_id' => $user->id, 'status' => SellerStatus::Approved, 'ai_enabled' => true]);

    return [$user, $vertical, $brand];
}

function savedAnswerWizard(User $user, Vertical $vertical, Brand $brand): Testable
{
    return Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->call('startNewProduct')
        ->call('selectVertical', $vertical->id)
        ->call('selectBrand', $brand->id)
        ->set('uploadedImages', [wizardPhoto()])
        ->call('savePhotos')
        ->assertSet('currentStep', 4);
}

function claudeCopyResponse(string $title): array
{
    return ['content' => [['type' => 'text', 'text' => json_encode([
        'title' => $title, 'description' => 'Seven rainbow rings stack on a wooden peg.', 'highlights' => ['Seven rainbow rings'],
        'generic_name' => 'Stacking toy', 'specs' => [],
    ])]], 'stop_reason' => 'end_turn'];
}

test('an answer that came back after the page stopped waiting is saved and used next time without paying again', function () {
    [$user, $vertical, $brand] = savedAnswerSeller();
    $wizard = savedAnswerWizard($user, $vertical, $brand)->call('writeWithAi');

    // The first answer comes so slowly that the seller's page gives up waiting first; later ones are quick
    $calls = 0;
    Http::fake(['api.anthropic.com/*' => function () use (&$calls, $wizard) {
        $calls++;
        if ($calls === 1) {
            test()->travel(WriteProductCopyJob::pageWaitSeconds() + 1)->seconds();
            $wizard->call('checkAiCopy')->assertSee('taking too long')->assertSet('aiJobToken', null);

            return Http::response(claudeCopyResponse('Wooden Stacking Rings Toy'));
        }

        return Http::response(claudeCopyResponse('Rainbow Ring Stacker'));
    }]);
    Queue::pushed(WriteProductCopyJob::class)->last()->handle();
    $wizard->assertSet('title', '');

    $saved = AiRequest::sole();
    expect($saved->status)->toBe(AiRequest::SUCCEEDED)
        ->and($saved->response)->toBeArray()
        ->and($saved->input_key)->toHaveLength(64)
        ->and($saved->delivered_at)->toBeNull();

    // The seller asks again: the saved answer fills the form, with no new AI call and no use of their limit
    $wizard->call('writeWithAi');
    Queue::pushed(WriteProductCopyJob::class)->last()->handle();
    $wizard->call('checkAiCopy')->assertSet('title', 'Wooden Stacking Rings Toy');

    Http::assertSentCount(1);
    expect(AiRequest::where('status', AiRequest::REUSED)->count())->toBe(1)
        ->and($saved->fresh()->delivered_at)->not->toBeNull();

    // Once shown, it is not reused: asking again gets a fresh version
    $wizard->call('writeWithAi');
    Queue::pushed(WriteProductCopyJob::class)->last()->handle();
    $wizard->call('checkAiCopy')->assertSet('title', 'Rainbow Ring Stacker');
    expect(AiRequest::where('status', AiRequest::SUCCEEDED)->count())->toBe(2);
});

test('blog drafts are written in the background with progress, then the draft opens', function () {
    Artisan::call('permissions:sync');
    Storage::fake('public');
    $rings = makeSearchableProduct(['title' => 'Rainbow Stacking Rings', 'vertical' => 'Stacking Toys', 'category' => 'Toys']);
    $vertical = Vertical::where('name', 'Stacking Toys')->firstOrFail();
    $admin = Admin::factory()->superAdmin()->create();

    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode([
        'title' => 'How to choose stacking toys', 'excerpt' => 'A short guide.', 'body' => "## Why stacking toys\n\nStacking rings build hand skills, colour sense and patience, and little ones come back to them for years.\n\n[[product:{$rings->variants()->first()->upid}]]",
        'tags' => ['Stacking toys'], 'seo_title' => 'Stacking toys guide', 'seo_description' => 'What to look for in stacking toys.',
    ])]], 'stop_reason' => 'end_turn'])]);

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.blog.ai-draft')
        ->set('subject', 'vertical')
        ->call('choose', $vertical->id, 'Stacking Toys')
        ->set('length', 'long')
        ->call('write')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="ai-draft-progress"');

    Queue::assertPushedOn('ai', WriteBlogDraftJob::class);
    expect(BlogPost::count())->toBe(0);

    app()->call([Queue::pushed(WriteBlogDraftJob::class)->last(), 'handle']);

    $post = BlogPost::sole();
    $page->call('checkDraft')->assertRedirect(route('admin.blog.edit', $post));
    expect(AiRequest::sole()->delivered_at)->not->toBeNull()
        ->and(config('ai.timeout'))->toBe(150);
});

test('a blog draft job the page no longer waits for ends without calling AI', function () {
    Artisan::call('permissions:sync');
    makeSearchableProduct(['title' => 'Rainbow Stacking Rings', 'vertical' => 'Stacking Toys', 'category' => 'Toys']);
    $vertical = Vertical::where('name', 'Stacking Toys')->firstOrFail();
    $admin = Admin::factory()->superAdmin()->create();

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.blog.ai-draft')
        ->set('subject', 'vertical')
        ->call('choose', $vertical->id, 'Stacking Toys')
        ->call('write');

    $this->travel(400)->seconds();
    $page->call('checkDraft')->assertHasErrors('ai')->assertSee('taking too long');

    app()->call([Queue::pushed(WriteBlogDraftJob::class)->last(), 'handle']);

    Http::assertNothingSent();
    expect(BlogPost::count())->toBe(0);
});
