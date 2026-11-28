<?php

use App\Enums\ProductImageStatus;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
});

/**
 * @return array{0: Product, 1: string}
 */
function galleryProduct(int $photos): array
{
    $product = makeSearchableProduct(['title' => 'Moon Lamp']);
    foreach (range(0, $photos - 1) as $i) {
        ProductImage::factory()->create([
            'product_id' => $product->id,
            'path' => "product-images/moon-{$i}.webp",
            'is_primary' => $i === 1, // the primary photo comes first even when it is not first in order
            'sort_order' => $i,
            'status' => ProductImageStatus::Live,
        ]);
    }
    ProductImage::factory()->create(['product_id' => $product->id, 'path' => 'product-images/pending.webp', 'is_primary' => false, 'status' => ProductImageStatus::PendingAdd]);

    $url = route('product.show', ['slug' => $product->slug, 'upid' => $product->variants()->value('upid')]);

    return [$product, $url];
}

test('every live photo gets a thumbnail, a dot and a full-screen slide, primary first', function () {
    [, $url] = galleryProduct(4);

    $html = $this->get($url)->assertOk()->getContent();

    expect(substr_count($html, 'aria-label="Show photo'))->toBe(12) // 4 thumbnails, 4 dots, 4 viewer thumbnails
        ->and($html)->toContain('aria-label="Show photo 4 of 4"')
        ->and($html)->not->toContain('pending.webp')
        // Primary photo leads the strip
        ->and(strpos($html, 'moon-1.webp'))->toBeLessThan(strpos($html, 'moon-0.webp'))
        // Only the first slide is fetched eagerly; the rest, and the full-screen copies, wait
        ->and(substr_count($html, 'fetchpriority="high"'))->toBe(1)
        ->and($html)->toContain('role="dialog"')
        ->and($html)->toContain('aria-label="Open photo 1 of 4 full screen"');
});

test('a single photo shows no thumbnails or dots but can still open full screen', function () {
    [, $url] = galleryProduct(1);

    $html = $this->get($url)->assertOk()->getContent();

    expect($html)->not->toContain('aria-label="Show photo')
        ->and($html)->toContain('aria-label="Open photo 1 of 1 full screen"')
        ->and($html)->toContain('role="dialog"');
});

test('a product without photos shows the placeholder and no viewer', function () {
    $product = makeSearchableProduct(['title' => 'Bare Product']);
    $url = route('product.show', ['slug' => $product->slug, 'upid' => $product->variants()->value('upid')]);

    $html = $this->get($url)->assertOk()->getContent();

    expect($html)->toContain('storage/products/placeholder.svg')
        ->and($html)->not->toContain('role="dialog"');
});
