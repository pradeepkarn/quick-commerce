<?php

use App\Branding\Services\BrandingService;
use App\Enums\SellerStatus;
use App\Models\ProductImage;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\ProductImageResizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('public');
});

/**
 * A JPEG (or PNG) of the given size written to the fake public disk.
 */
function storeTestPhoto(string $path, int $width, int $height, string $type = 'jpg'): void
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, 200, 120, 40));

    ob_start();
    $type === 'png' ? imagepng($image) : imagejpeg($image, null, 90);
    Storage::disk('public')->put($path, (string) ob_get_clean());
    imagedestroy($image);
}

/**
 * The same JPEG with an EXIF APP1 segment saying "rotate 90° clockwise to view" (orientation 6), as phones write it.
 */
function withExifOrientation(string $jpeg, int $orientation): string
{
    $tiff = 'MM'."\x00\x2A".pack('N', 8)
        .pack('n', 1)
        .pack('n', 0x0112).pack('n', 3).pack('N', 1).pack('n', $orientation)."\x00\x00"
        .pack('N', 0);
    $app1 = "Exif\x00\x00".$tiff;

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);
}

test('a large photo gets every standard width as WebP and nothing larger', function () {
    storeTestPhoto('product-images/big.jpg', 3000, 2000);
    $image = ProductImage::factory()->create(['path' => 'product-images/big.jpg']);

    // The upload job ran (sync queue in tests)
    $image->refresh();
    expect($image->resized_widths)->toBe([320, 640, 960, 1280])
        ->and($image->width)->toBe(3000)
        ->and($image->height)->toBe(2000);

    foreach ([320, 640, 960, 1280] as $w) {
        $path = "product-images/big-{$w}.webp";
        Storage::disk('public')->assertExists($path);
        [$actualWidth, $actualHeight, $type] = getimagesize(Storage::disk('public')->path($path));
        expect($actualWidth)->toBe($w)
            ->and($actualHeight)->toBe((int) round(2000 * $w / 3000))
            ->and($type)->toBe(IMAGETYPE_WEBP);
    }
});

test('a small photo is never upscaled but still gets a WebP at its own width', function () {
    storeTestPhoto('product-images/small.png', 500, 500, 'png');
    $image = ProductImage::factory()->create(['path' => 'product-images/small.png']);

    expect($image->refresh()->resized_widths)->toBe([320, 500]);
    Storage::disk('public')->assertMissing('product-images/small-640.webp');
});

test('phone photos saved sideways are turned upright', function () {
    storeTestPhoto('product-images/phone.jpg', 300, 200);
    $disk = Storage::disk('public');
    $disk->put('product-images/phone.jpg', withExifOrientation($disk->get('product-images/phone.jpg'), 6));

    $image = ProductImage::factory()->create(['path' => 'product-images/phone.jpg'])->refresh();

    expect([$image->width, $image->height])->toBe([200, 300]);
    expect(array_slice(getimagesize($disk->path('product-images/phone-200.webp')), 0, 2))->toBe([200, 300]);
});

test('svg, missing and unreadable files are marked done with nothing generated', function () {
    Storage::disk('public')->put('product-images/fake.jpg', 'not really an image');

    foreach (['products/placeholder.svg', 'product-images/missing.jpg', 'product-images/fake.jpg'] as $path) {
        $image = ProductImage::factory()->create(['path' => $path])->refresh();
        expect($image->resized_widths)->toBe([], $path)
            ->and($image->srcset())->toBeNull()
            ->and($image->url(640))->toBe(asset("storage/{$path}"));
    }
});

test('url picks the smallest resized copy that is wide enough, and srcset lists them all', function () {
    $image = (new ProductImage)->forceFill(['path' => 'product-images/a.jpg', 'resized_widths' => [320, 640, 960, 1280]]);

    expect($image->url())->toBe(asset('storage/product-images/a.jpg'))
        ->and($image->url(300))->toBe(asset('storage/product-images/a-320.webp'))
        ->and($image->url(700))->toBe(asset('storage/product-images/a-960.webp'))
        ->and($image->url(5000))->toBe(asset('storage/product-images/a-1280.webp'))
        ->and($image->srcset())->toBe(
            asset('storage/product-images/a-320.webp').' 320w, '
            .asset('storage/product-images/a-640.webp').' 640w, '
            .asset('storage/product-images/a-960.webp').' 960w, '
            .asset('storage/product-images/a-1280.webp').' 1280w'
        );

    // Not processed yet: the original
    $pending = (new ProductImage)->forceFill(['path' => 'product-images/b.jpg', 'resized_widths' => null]);
    expect($pending->url(640))->toBe(asset('storage/product-images/b.jpg'))
        ->and($pending->srcset())->toBeNull();
});

test('deleting an image removes its resized copies', function () {
    storeTestPhoto('product-images/gone.jpg', 1000, 1000);
    $image = ProductImage::factory()->create(['path' => 'product-images/gone.jpg'])->refresh();
    Storage::disk('public')->assertExists('product-images/gone-640.webp');

    $image->delete();

    Storage::disk('public')->assertMissing('product-images/gone-320.webp');
    Storage::disk('public')->assertMissing('product-images/gone-640.webp');
    Storage::disk('public')->assertMissing('product-images/gone-1000.webp');
});

test('the backfill command resizes images that were never processed', function () {
    storeTestPhoto('product-images/old.jpg', 800, 600);
    $image = ProductImage::factory()->create(['path' => 'product-images/old.jpg']);
    $image->forceFill(['resized_widths' => null, 'width' => null, 'height' => null])->saveQuietly();
    Storage::disk('public')->delete(['product-images/old-320.webp', 'product-images/old-640.webp', 'product-images/old-800.webp']);

    $this->artisan('images:resize-products')->assertSuccessful();

    expect($image->refresh()->resized_widths)->toBe([320, 640, 800]);
    Storage::disk('public')->assertExists('product-images/old-800.webp');
});

test('the product page serves the resized image with srcset and fetches it first', function () {
    $product = makeSearchableProduct();
    $variant = $product->variants()->firstOrFail();
    storeTestPhoto('product-images/pdp.jpg', 2000, 2000);
    ProductImage::factory()->create(['product_id' => $product->id, 'path' => 'product-images/pdp.jpg']);

    $html = $this->get(route('product.show', ['slug' => $product->slug, 'upid' => $variant->upid]))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('src="'.asset('storage/product-images/pdp-960.webp').'"')
        ->toContain('srcset="'.asset('storage/product-images/pdp-320.webp').' 320w')
        ->toContain('fetchpriority="high"')
        ->toContain('width="2000"');
});

test('seller photo uploads accept real images and reject HTML or SVG renamed to .jpg', function () {
    $user = User::factory()->create();
    SellerProfile::factory()->create(['user_id' => $user->id, 'status' => SellerStatus::Approved]);

    Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->set('uploadedImages', [UploadedFile::fake()->image('photo.jpg', 800, 800)])
        ->assertHasNoErrors();

    // Outside tests Livewire reads the type from the file's contents; fake uploads declare it instead
    foreach ([
        'text/html' => '<!doctype html><html><body><script>alert(1)</script></body></html>',
        'image/svg+xml' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    ] as $detectedType => $payload) {
        Livewire::actingAs($user)
            ->test('pages::seller.products-create')
            ->set('uploadedImages', [UploadedFile::fake()->createWithContent('photo.jpg', $payload)->mimeType($detectedType)])
            ->assertHasErrors('uploadedImages.0')
            ->assertSet('uploadedImages', []);
    }
});

test('public storage refuses to serve scripts or pages', function () {
    $rules = file_get_contents(storage_path('app/public/.htaccess'));

    expect($rules)->toContain('Require all denied')
        ->toContain('html?')
        ->toContain('php_flag engine off')
        ->toContain('sandbox');
});

test('logos are scaled down to the size the site shows them, keeping their format', function () {
    storeTestPhoto('branding/logo.png', 2000, 500, 'png');
    storeTestPhoto('branding/wide.png', 4000, 400, 'png');
    storeTestPhoto('branding/small.png', 300, 80, 'png');
    $branding = app(BrandingService::class);

    expect($branding->shrinkLogo('branding/logo.png'))->toBeTrue()
        ->and($branding->shrinkLogo('branding/wide.png'))->toBeTrue()
        ->and($branding->shrinkLogo('branding/small.png'))->toBeFalse();

    $disk = Storage::disk('public');
    expect(array_slice(getimagesize($disk->path('branding/logo.png')), 0, 3))->toBe([640, 160, IMAGETYPE_PNG])
        ->and(array_slice(getimagesize($disk->path('branding/wide.png')), 0, 2))->toBe([960, 96])
        ->and(array_slice(getimagesize($disk->path('branding/small.png')), 0, 2))->toBe([300, 80]);
});

test('resized file names sit beside the original', function () {
    expect(ProductImageResizer::resizedPath('product-images/abc.jpeg', 640))->toBe('product-images/abc-640.webp')
        ->and(ProductImageResizer::resizedPath('abc.png', 320))->toBe('abc-320.webp');
});
