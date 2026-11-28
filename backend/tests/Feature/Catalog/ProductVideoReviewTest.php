<?php

use App\Catalog\Contracts\VideoTranscoder;
use App\Catalog\Enums\ProductVideoReview;
use App\Catalog\Enums\ProductVideoStatus;
use App\Catalog\Models\ProductVideo;
use App\Catalog\Services\ProductVideoService;
use App\Enums\ProductQcStatus;
use App\Models\Admin;
use App\Models\Product;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Product videos V2 (docs/prompts/product-videos.md): admin QC of videos and the product page video tile.
 */

require_once __DIR__.'/../../Support/ProductVideoScenarios.php';

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    app()->instance(VideoTranscoder::class, new FakeVideoTranscoder);
});

function uploadVideo(Product $product, string $name = 'clip.mp4'): ProductVideo
{
    return app(ProductVideoService::class)->store($product, videoFile($name), null)->fresh();
}

function productPageUrl(Product $product): string
{
    return route('product.show', ['slug' => $product->slug, 'upid' => $product->variants()->value('upid')]);
}

/**
 * @return list<array<string, mixed>>
 */
function pageJsonLd(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);

    return collect($m[1])->flatMap(function ($json) {
        $data = json_decode($json, true);

        return isset($data['@graph']) ? $data['@graph'] : (array_is_list($data) ? $data : [$data]);
    })->all();
}

test('a processed video waits for review and is not on the product page or in structured data', function () {
    [, $product] = videoSellerProduct();
    $video = uploadVideo($product);

    expect($video->isReady())->toBeTrue()
        ->and($video->review_status)->toBe(ProductVideoReview::Pending);

    $html = $this->get(productPageUrl($product))->assertOk()
        ->assertDontSeeHtml('data-test="gallery-video"')
        ->getContent();

    expect(collect(pageJsonLd($html))->pluck('@type'))->not->toContain('VideoObject')
        ->and($html)->not->toContain($video->url());
});

test('an approved video shows as a tile that loads nothing until tapped, with a VideoObject', function () {
    [, $product] = videoSellerProduct();
    $video = uploadVideo($product);
    app(ProductVideoService::class)->approve($video, Admin::factory()->create());

    $html = $this->get(productPageUrl($product))->assertOk()
        ->assertSeeHtml('data-test="gallery-video"')
        ->assertSee('0:12')
        ->getContent();

    expect($html)->toContain('preload="none"')
        ->and($html)->not->toContain('preload="auto"');

    $object = collect(pageJsonLd($html))->firstWhere('@type', 'VideoObject');
    expect($object)->not->toBeNull()
        ->and($object['name'])->toBe('Dino Night Lamp')
        ->and($object['contentUrl'])->toBe($video->url())
        ->and($object['thumbnailUrl'])->toBe([$video->posterUrl()])
        ->and($object['duration'])->toBe('PT12S')
        ->and($object)->toHaveKeys(['description', 'uploadDate']);
});

test('a rejected video is not shown and the seller sees the reason', function () {
    [$user, $product] = videoSellerProduct();
    $video = uploadVideo($product);
    app(ProductVideoService::class)->reject($video, Admin::factory()->create(), 'The video is blurry and dark.');

    $this->get(productPageUrl($product))->assertOk()->assertDontSeeHtml('data-test="gallery-video"');

    Livewire::actingAs($user)
        ->test('pages::seller.products-edit', ['product' => $product])
        ->assertSeeHtml('data-test="product-video-rejected"')
        ->assertSee('Rejected: The video is blurry and dark.');
});

test('a new video on an approved product keeps it on sale and the old video showing until approved', function () {
    [$user, $product] = videoSellerProduct();
    $service = app(ProductVideoService::class);
    $old = uploadVideo($product, 'old.mp4');
    $service->approve($old, Admin::factory()->create());

    Livewire::actingAs($user)
        ->test('pages::seller.products-edit', ['product' => $product])
        ->set('videoUpload', videoFile('new.mp4'))
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="product-video-pending"')
        ->assertSeeHtml('data-test="product-video-live-note"');

    $new = ProductVideo::latest('id')->first();
    expect($new->id)->not->toBe($old->id)
        ->and(ProductVideo::count())->toBe(2)
        ->and($product->fresh()->qc_status)->toBe(ProductQcStatus::Approved)
        ->and($service->shown($product)?->id)->toBe($old->id);

    $this->get(productPageUrl($product))->assertOk()->assertSee($old->url(), false)->assertDontSee($new->url(), false);

    $service->approve($new, Admin::factory()->create());

    expect(ProductVideo::pluck('id')->all())->toBe([$new->id])
        ->and($service->shown($product)?->id)->toBe($new->id);
    Storage::disk('public')->assertMissing([$old->path, $old->poster_path]);
});

test('admin sees a Videos to review tab with a count and approves or rejects from the review panel', function () {
    $admin = Admin::factory()->superAdmin()->create();
    [, $product] = videoSellerProduct();
    [, $other] = videoSellerProduct();
    $video = uploadVideo($product);
    $otherVideo = uploadVideo($other);

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.catalog.products')
        ->assertSeeHtml('data-test="videos-tab"')
        ->set('status_filter', 'videos')
        ->assertSee('Dino Night Lamp')
        ->assertSet('status_filter', 'videos');
    expect($page->instance()->videoReviewCount)->toBe(2)
        ->and($page->instance()->products->total())->toBe(2);

    $page->call('openReviewModal', $product->id)
        ->assertSeeHtml('data-test="video-review"')
        ->call('approveVideo', $video->id)
        ->assertSeeHtml('data-test="video-status"');
    expect($video->fresh()->review_status)->toBe(ProductVideoReview::Approved)
        ->and($video->fresh()->reviewed_by_admin_id)->toBe($admin->id);

    $page->call('openReviewModal', $other->id)
        ->call('rejectVideo', $otherVideo->id)
        ->assertHasErrors('video_rejection_reason')
        ->set('video_rejection_reason', 'Shows another brand.')
        ->call('rejectVideo', $otherVideo->id)
        ->assertHasNoErrors();
    expect($otherVideo->fresh()->review_status)->toBe(ProductVideoReview::Rejected)
        ->and($otherVideo->fresh()->review_reason)->toBe('Shows another brand.')
        ->and($page->instance()->videoReviewCount)->toBe(0);
});

test('approving a product does not approve its video, and a failed video never reaches review', function () {
    $admin = Admin::factory()->superAdmin()->create();
    [, $product] = videoSellerProduct();
    $video = uploadVideo($product);

    expect(ProductVideo::awaitingReview()->pluck('id')->all())->toBe([$video->id]);

    $video->update(['status' => ProductVideoStatus::Failed, 'path' => null]);
    expect(ProductVideo::awaitingReview()->count())->toBe(0);

    Livewire::actingAs($admin, 'admin')->test('pages::admin.catalog.products')->call('approveVideo', $video->id);
    expect($video->fresh()->review_status)->toBe(ProductVideoReview::Pending);
});

test('only admins with catalog QC can review videos', function () {
    $admin = Admin::factory()->create();
    [, $product] = videoSellerProduct();
    $video = uploadVideo($product);

    Livewire::actingAs($admin, 'admin')->test('pages::admin.catalog.products')
        ->call('approveVideo', $video->id)
        ->assertForbidden();

    expect($video->fresh()->review_status)->toBe(ProductVideoReview::Pending);
});
