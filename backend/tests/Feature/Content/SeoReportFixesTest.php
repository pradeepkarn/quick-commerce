<?php

use App\Content\Models\ContentMedia;
use App\Content\Services\ContentMediaResizer;
use App\Content\Services\MediaUploadService;
use App\Content\Services\PageResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| Fixes from the 2026-11-11 SEO audit: smaller banner and tile images for phones, and /llms.txt.
*/

test('an uploaded banner gets smaller WebP copies and a srcset', function () {
    Storage::fake('public');

    $media = app(MediaUploadService::class)->upload(UploadedFile::fake()->image('tile.jpg', 1080, 1080), 'A lamp');

    expect(ContentMediaResizer::widthsOf($media->fresh()))->toBe([480, 800]);
    Storage::disk('public')->assertExists(ContentMediaResizer::resizedPath($media->path, 480));
    Storage::disk('public')->assertExists(ContentMediaResizer::resizedPath($media->path, 800));

    $srcset = $media->fresh()->webpSrcset();
    expect($srcset)->toContain('-480.webp 480w')->toContain('-800.webp 800w')->toContain('1080w');

    $dto = app(PageResolver::class)->resolveMedia($media->fresh());
    expect($dto->webpSrcset)->toBe($srcset);

    // Deleting the media removes the copies too
    app(MediaUploadService::class)->delete($media->fresh());
    Storage::disk('public')->assertMissing(ContentMediaResizer::resizedPath($media->path, 480));
});

test('a small image gets no copies, and the backfill command adds copies to older images', function () {
    Storage::fake('public');

    $small = app(MediaUploadService::class)->upload(UploadedFile::fake()->image('icon.png', 300, 300), 'Icon');
    expect(ContentMediaResizer::widthsOf($small->fresh()))->toBe([])->and($small->fresh()->webpSrcset())->toBeNull();

    // An image from before copies existed
    $file = UploadedFile::fake()->image('old.jpg', 1920, 720);
    $path = $file->storeAs('content-media', 'media-old.jpg', 'public');
    $old = ContentMedia::create(['filename' => 'old.jpg', 'disk' => 'public', 'path' => $path, 'mime_type' => 'image/jpeg',
        'size_bytes' => 1000, 'width' => 1920, 'height' => 720, 'alt_text' => 'Old banner']);

    $this->artisan('images:resize-content')->assertSuccessful();

    expect(ContentMediaResizer::widthsOf($old->fresh()))->toBe([480, 800, 1200]);
});

test('the image asks for a smaller copy only when given sizes', function () {
    Storage::fake('public');
    $media = app(MediaUploadService::class)->upload(UploadedFile::fake()->image('tile.jpg', 1080, 1080), 'A lamp');
    $dto = app(PageResolver::class)->resolveMedia($media->fresh());

    $html = view('components.content.sections.media-image', ['media' => $dto, 'sizes' => '50vw'])->render();
    expect($html)->toContain('sizes="50vw"')->toContain('-480.webp 480w');

    // Without sizes nothing changes: the full WebP only
    $plain = view('components.content.sections.media-image', ['media' => $dto])->render();
    expect($plain)->not->toContain('480w');
});

test('llms.txt describes the shop and links its pages', function () {
    config(['seo.indexing' => true]);

    $this->get('/llms.txt')->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertSee('# Khilauna', false)
        ->assertSee('acrylic LED table lamps', false)
        ->assertSee(route('products.index'), false)
        ->assertSee(route('grievance-officer'), false);
});
