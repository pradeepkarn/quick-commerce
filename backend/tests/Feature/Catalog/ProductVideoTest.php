<?php

use App\Catalog\Contracts\VideoTranscoder;
use App\Catalog\Enums\ProductVideoStatus;
use App\Catalog\Models\ProductVideo;
use App\Enums\ProductQcStatus;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/ProductVideoScenarios.php';

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    $this->transcoder = new FakeVideoTranscoder;
    app()->instance(VideoTranscoder::class, $this->transcoder);
});

test('a seller uploads a video on the edit page; it is converted with a poster and the original is deleted', function () {
    [$user, $product] = videoSellerProduct();

    Livewire::actingAs($user)
        ->test('pages::seller.products-edit', ['product' => $product])
        ->set('videoUpload', videoFile())
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="product-video-preview"')
        ->assertSee('0:12');

    $video = ProductVideo::sole();
    expect($video->status)->toBe(ProductVideoStatus::Ready)
        ->and($video->product_id)->toBe($product->id)
        ->and($video->duration_ms)->toBe(12_000)
        ->and($video->height)->toBe(720)
        ->and($video->original_path)->toBeNull()
        ->and($video->path)->toStartWith('product-videos/'.$product->id.'/')
        ->and($video->path)->toEndWith('.mp4')
        ->and($video->poster_path)->toEndWith('.jpg');

    Storage::disk('public')->assertExists([$video->path, $video->poster_path]);
    expect(Storage::disk('local')->allFiles('product-video-uploads'))->toBe([])
        ->and(Storage::disk('local')->allFiles('product-video-work'))->toBe([]);
});

test('a new video replaces the old one, and remove deletes it with its files', function () {
    [$user, $product] = videoSellerProduct();

    $page = Livewire::actingAs($user)->test('pages::seller.products-edit', ['product' => $product])
        ->set('videoUpload', videoFile('first.mp4'));
    $first = ProductVideo::sole();

    $page->set('videoUpload', videoFile('second.mov', 2048, 'video/quicktime'))->assertHasNoErrors();
    $second = ProductVideo::sole();

    expect($second->id)->not->toBe($first->id);
    Storage::disk('public')->assertMissing([$first->path, $first->poster_path]);
    Storage::disk('public')->assertExists($second->path);

    $page->call('removeVideo');
    expect(ProductVideo::count())->toBe(0);
    Storage::disk('public')->assertMissing([$second->path, $second->poster_path]);
});

test('wrong files are refused at once and nothing is kept', function (string $name, string $mime, int $kb, string $message) {
    [$user, $product] = videoSellerProduct();

    Livewire::actingAs($user)
        ->test('pages::seller.products-edit', ['product' => $product])
        ->set('videoUpload', videoFile($name, $kb, $mime))
        ->assertHasErrors('videoUpload')
        ->assertSee($message);

    expect(ProductVideo::count())->toBe(0);
})->with([
    'not a video' => ['notes.pdf', 'application/pdf', 100, 'MP4, MOV or WebM'],
    'a script renamed' => ['clip.mp4', 'text/html', 10, 'MP4, MOV or WebM'],
    'too large' => ['big.mp4', 'video/mp4', 101 * 1024, '100 MB or smaller'],
]);

test('a video that is too long, unreadable, or cannot be processed fails with a reason the seller can act on', function () {
    [$user, $product] = videoSellerProduct();
    $page = Livewire::actingAs($user)->test('pages::seller.products-edit', ['product' => $product]);

    $this->transcoder->durationMs = 75_000;
    $page->set('videoUpload', videoFile())->assertSeeHtml('data-test="product-video-failed"')->assertSee('Keep it to 60 seconds or less');
    expect(ProductVideo::sole()->status)->toBe(ProductVideoStatus::Failed);

    $this->transcoder->durationMs = 12_000;
    $this->transcoder->unreadable = true;
    $page->set('videoUpload', videoFile())->assertSee('could not be read as a video');

    $this->transcoder->unreadable = false;
    $this->transcoder->available = false;
    $page->set('videoUpload', videoFile())->assertSee('not set up on this server');

    expect(ProductVideo::sole()->original_path)->toBeNull()
        ->and(Storage::disk('local')->allFiles('product-video-uploads'))->toBe([])
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

test('only the seller who created the product can add or remove its video', function () {
    [, $product] = videoSellerProduct();
    $other = User::factory()->create();
    $otherSeller = SellerProfile::factory()->create(['user_id' => $other->id, 'status' => 'approved']);
    $product->listings()->first()->update(['seller_profile_id' => $otherSeller->id]);

    Livewire::actingAs($other)
        ->test('pages::seller.products-edit', ['product' => $product])
        ->assertDontSeeHtml('data-test="product-video-field"')
        ->set('videoUpload', videoFile())
        ->assertHasErrors('videoUpload');

    expect(ProductVideo::count())->toBe(0);
});

test('the wizard adds a video to the draft at the photo step', function () {
    [$user, $product] = videoSellerProduct();
    $product->update(['qc_status' => ProductQcStatus::Draft]);

    Livewire::actingAs($user)
        ->withQueryParams(['draft' => $product->id])
        ->test('pages::seller.products-create')
        ->set('currentStep', 3)
        ->assertSeeHtml('data-test="product-video-field"')
        ->set('videoUpload', videoFile())
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="product-video-preview"');

    expect(ProductVideo::sole()->product_id)->toBe($product->id);
});
