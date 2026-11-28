<?php

use App\Catalog\Enums\ProductVideoReview;
use App\Catalog\Enums\ProductVideoStatus;
use App\Catalog\Models\ProductVideo;
use App\Enums\ListingStatus;
use App\Insights\Models\InsightEvent;
use App\Insights\Models\InsightSetting;
use App\Insights\VisitorTracker;
use App\Models\Listing;
use App\Models\Product;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * "Watch and shop" on the home page (docs/prompts/product-videos.md, V3).
 */
beforeEach(function () {
    Storage::fake('public');
});

/**
 * Just the Watch and shop section: the same products also appear in the home page's other rows.
 */
function watchRow(string $html): string
{
    $start = strpos($html, 'data-test="home-watch-and-shop"');

    return $start === false ? '' : substr($html, $start, strpos($html, '</section>', $start) - $start);
}

function reelProduct(string $title, ProductVideoReview $review = ProductVideoReview::Approved, int $price = 49900): Product
{
    $product = makeSearchableProduct(['title' => $title, 'selling_price' => $price, 'mrp' => 79900]);
    ProductVideo::create([
        'product_id' => $product->id,
        'status' => ProductVideoStatus::Ready,
        'review_status' => $review,
        'path' => "product-videos/{$product->id}/clip.mp4",
        'poster_path' => "product-videos/{$product->id}/clip.jpg",
        'duration_ms' => 20_000,
        'width' => 406,
        'height' => 720,
        'processed_at' => now(),
    ]);

    return $product->fresh();
}

test('the row shows with three approved videos on sale, with live prices and no video file in the page', function () {
    $products = collect(['Moon Lamp', 'Star Lamp', 'Heart Lamp'])->map(fn ($t) => reelProduct($t));

    $html = $this->get('/')->assertOk()
        ->assertSeeHtml('data-test="home-watch-and-shop"')
        ->assertSee('Watch and shop')
        ->assertSee(['Moon Lamp', 'Star Lamp', 'Heart Lamp'])
        ->assertSee('₹'.number_format($products[0]->min_price / 100))
        ->assertSee('0:20')
        ->getContent();

    // Posters only: every video waits for its file in data-src until it is opened
    expect(preg_match('/<video[^>]*\ssrc="/', $html))->toBe(0)
        ->and(substr_count($html, 'data-test="reel-card"'))->toBe(3)
        ->and($html)->toContain('preload="none"')
        ->and($html)->toContain(Storage::disk('public')->url("product-videos/{$products[0]->id}/clip.jpg"));
});

test('the row hides with fewer than three, and leaves out pending, rejected and not-on-sale videos', function () {
    reelProduct('Moon Lamp');
    reelProduct('Star Lamp');
    reelProduct('Pending Lamp', ProductVideoReview::Pending);
    reelProduct('Rejected Lamp', ProductVideoReview::Rejected);

    $this->get('/')->assertOk()->assertDontSeeHtml('data-test="home-watch-and-shop"');

    $off = reelProduct('Sold Out Lamp');
    Listing::whereHas('variant', fn ($q) => $q->where('product_id', $off->id))->update(['status' => ListingStatus::Inactive]);
    $off->refresh()->update(['buy_box_listing_id' => null]);

    $this->get('/')->assertOk()->assertDontSeeHtml('data-test="home-watch-and-shop"');

    reelProduct('Heart Lamp');
    $html = watchRow($this->get('/')->assertOk()->getContent());
    expect(substr_count($html, 'data-test="reel-card"'))->toBe(3)
        ->and($html)->not->toContain('Pending Lamp')
        ->and($html)->not->toContain('Rejected Lamp')
        ->and($html)->not->toContain('Sold Out Lamp');
});

test('the newest videos come first, at most twelve', function () {
    $titles = collect(range(1, 14))->map(fn ($n) => "Lamp number {$n}");
    $titles->each(fn ($t) => reelProduct($t));

    $html = watchRow($this->get('/')->assertOk()->getContent());
    expect(substr_count($html, 'data-test="reel-card"'))->toBe(12)
        ->and(strpos($html, 'Lamp number 14'))->toBeLessThan(strpos($html, 'Lamp number 13'))
        ->and($html)->not->toContain('Lamp number 2<')
        ->and($html)->not->toContain('Lamp number 1<');
});

test('a played video is recorded only for visitors who allowed it, and only for videos in the row', function () {
    $products = collect(['Moon Lamp', 'Star Lamp', 'Heart Lamp'])->map(fn ($t) => reelProduct($t));
    $outside = makeSearchableProduct(['title' => 'No Video Lamp']);
    InsightSetting::query()->create(['tracking_enabled' => true, 'retention_days' => 180, 'banner_version' => 1]);
    $visitor = (string) Str::ulid();

    Livewire::withCookies([VisitorTracker::CONSENT_COOKIE => 'essential.1', VisitorTracker::VISITOR_COOKIE => $visitor])
        ->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/130.0'])
        ->test('pages::storefront.home-page')
        ->call('videoPlayed', $products[0]->id);
    app(VisitorTracker::class)->flush();
    expect(InsightEvent::where('type', 'video_play')->count())->toBe(0);

    app()->forgetInstance(VisitorTracker::class);
    Livewire::withCookies([VisitorTracker::CONSENT_COOKIE => 'all.1', VisitorTracker::VISITOR_COOKIE => $visitor])
        ->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/130.0'])
        ->test('pages::storefront.home-page')
        ->call('videoPlayed', $products[0]->id)
        ->call('videoPlayed', $outside->id);
    app(VisitorTracker::class)->flush();

    expect(InsightEvent::where('type', 'video_play')->pluck('subject_id')->all())->toBe([$products[0]->id]);
});
