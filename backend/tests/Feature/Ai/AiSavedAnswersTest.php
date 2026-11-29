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
| Every AI answer is saved in ai_requests. One that never reached anyone (it came back after the page stopped
| waiting) answers the same question again for free. All AI answers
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
        ->assertSet('currentStep', 3);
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
