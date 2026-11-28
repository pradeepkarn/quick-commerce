<?php

use App\Ai\Jobs\WriteProductCopyJob;
use App\Ai\Models\AiRequest;
use App\Enums\AttributeType;
use App\Enums\BrandStatus;
use App\Enums\SellerStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Models\VerticalAttribute;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| "Write with AI" on the server runs as a background job (config ai.queue_connection), so a slow provider cannot
| time out the page. These tests use a faked Claude answer; no real AI is called.
*/

beforeEach(function () {
    config([
        'ai.provider' => 'claude', 'ai.api_key' => 'test-key', 'ai.model' => null,
        'ai.queue_connection' => 'database', 'ai.queue' => 'ai', 'ai.background_timeout' => 150,
    ]);
    Http::preventStrayRequests();
    Queue::fake();

    $this->brand = Brand::create(['name' => 'Generic', 'slug' => 'generic', 'status' => BrandStatus::Approved]);
    $category = Category::create(['name' => 'Toys']);
    $this->vertical = Vertical::create(['category_id' => $category->id, 'name' => 'Stacking Toys', 'hsn_code' => '9503', 'gst_rate' => 12.0]);
    VerticalAttribute::create([
        'vertical_id' => $this->vertical->id, 'name' => 'Material', 'code' => 'material', 'type' => AttributeType::Select, 'is_variant' => false,
        'options' => [['label' => 'Wood', 'value' => 'wood', 'is_active' => true]],
    ]);

    $this->user = User::factory()->create();
    $this->seller = SellerProfile::factory()->create(['user_id' => $this->user->id, 'status' => SellerStatus::Approved, 'ai_enabled' => true]);
});

function backgroundWizard(): Testable
{
    return Livewire::actingAs(test()->user)
        ->test('pages::seller.products-create')
        ->call('startNewProduct')
        ->call('selectVertical', test()->vertical->id)
        ->call('selectBrand', test()->brand->id)
        ->set('uploadedImages', [wizardPhoto()])
        ->call('savePhotos')
        ->assertSet('currentStep', 4);
}

function fakeClaudeCopy(): void
{
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode([
        'title' => 'Wooden Stacking Rings Toy',
        'description' => 'Seven rainbow rings stack on a wooden peg.',
        'highlights' => ['Seven rainbow rings'],
        'generic_name' => 'Stacking toy',
        'specs' => [['code' => 'material', 'value' => 'Wood']],
    ])]], 'stop_reason' => 'end_turn'])]);
}

function pushedCopyJob(): WriteProductCopyJob
{
    return Queue::pushed(WriteProductCopyJob::class)->last();
}

test('the page shows progress while AI writes in the background, then fills the form when the answer arrives', function () {
    fakeClaudeCopy();

    $wizard = backgroundWizard()
        ->call('writeWithAi')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="ai-progress"')
        ->assertSet('title', '');

    Queue::assertPushedOn('ai', WriteProductCopyJob::class);
    expect(pushedCopyJob()->connection)->toBe('database');

    // A second click while it writes starts nothing new
    $wizard->call('writeWithAi');
    Queue::assertPushed(WriteProductCopyJob::class, 1);

    // The worker answers; the next check fills the form and the bar goes away
    pushedCopyJob()->handle();
    $wizard->call('checkAiCopy')
        ->assertSet('title', 'Wooden Stacking Rings Toy')
        ->assertSet('generic_name', 'Stacking toy')
        ->assertSet('aiJobToken', null)
        ->assertDontSeeHtml('data-test="ai-progress"')
        ->assertSee('AI filled this in from your photos');

    expect(AiRequest::sole()->status)->toBe(AiRequest::SUCCEEDED);
});

test('the background job waits longer for the provider than a page request could', function () {
    fakeClaudeCopy();
    backgroundWizard()->call('writeWithAi');

    pushedCopyJob()->handle();

    expect(config('ai.timeout'))->toBe(150)
        ->and(pushedCopyJob()->timeout)->toBe(180)
        ->and(pushedCopyJob()->tries)->toBe(1);
});

test('when the page has given up, the stale job ends without calling AI and its answer never appears', function () {
    fakeClaudeCopy();
    $wizard = backgroundWizard()->call('writeWithAi');

    $this->travel(WriteProductCopyJob::pageWaitSeconds() + 1)->seconds();
    $wizard->call('checkAiCopy')
        ->assertHasErrors('ai')
        ->assertSee('taking too long')
        ->assertSet('aiJobToken', null);

    pushedCopyJob()->handle();

    Http::assertNothingSent();
    expect(AiRequest::count())->toBe(0);
    $wizard->call('checkAiCopy')->assertSet('title', '');
});

test('a job that starts too late to finish in time is skipped without a paid AI request', function () {
    fakeClaudeCopy();
    $wizard = backgroundWizard()->call('writeWithAi');

    // The worker picks it up after 2 minutes: 120 s + 150 s for AI would end after the page stops waiting (210 s)
    $this->travel(120)->seconds();
    pushedCopyJob()->handle();

    Http::assertNothingSent();
    $wizard->call('checkAiCopy')
        ->assertHasErrors('ai')
        ->assertSee('AI was busy and could not start in time')
        ->assertSet('aiJobToken', null);
});

test('a worker that crashes or times out tells the page instead of leaving it waiting', function () {
    $wizard = backgroundWizard()->call('writeWithAi');

    pushedCopyJob()->failed(new RuntimeException('worker killed'));

    $wizard->call('checkAiCopy')
        ->assertHasErrors('ai')
        ->assertSee('could not finish writing this product')
        ->assertSet('aiJobToken', null);
});

test('limits are checked before the job is queued', function () {
    $this->seller->update(['ai_enabled' => false]);

    backgroundWizard()->call('writeWithAi')->assertHasErrors('ai');

    Queue::assertNotPushed(WriteProductCopyJob::class);
});
