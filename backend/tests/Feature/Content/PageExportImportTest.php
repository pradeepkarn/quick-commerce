<?php

use App\Content\Enums\LinkType;
use App\Content\Enums\PageStatus;
use App\Content\Enums\PageType;
use App\Content\Enums\SectionVisibility;
use App\Content\Models\ContentMedia;
use App\Content\Models\ContentPage;
use App\Content\Models\ContentPageVersion;
use App\Content\Models\ContentSection;
use App\Content\Models\ContentSectionItem;
use App\Content\Services\PageExportService;
use App\Content\Services\PageImportService;
use App\Content\Services\PagePublishService;
use App\Content\Services\PageResolver;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Category;
use App\Support\AdminPermissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Artisan::call('permissions:sync');
    Storage::fake('public');
});

test('exporting a page produces a valid zip archive containing manifest and media', function () {
    // 1. Create dummy image on fake disk
    $imageContent = 'fake-image-bytes-'.uniqid();
    Storage::disk('public')->put('content-media/banner.webp', $imageContent);

    $media = ContentMedia::create([
        'filename' => 'banner.webp',
        'disk' => 'public',
        'path' => 'content-media/banner.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => strlen($imageContent),
        'width' => 1200,
        'height' => 400,
        'alt_text' => 'Homepage Banner',
    ]);

    // 2. Create Page with section & item referencing media
    $page = ContentPage::create([
        'title' => 'Festive Mega Sale',
        'slug' => 'festive-mega-sale',
        'type' => PageType::Landing,
        'status' => PageStatus::Draft,
        'seo_title' => 'Festive Mega Sale Toys',
        'seo_description' => 'Great toy discounts',
    ]);

    $section = ContentSection::create([
        'page_id' => $page->id,
        'type' => 'hero_carousel',
        'schema_version' => 1,
        'position' => 1,
        'visibility' => SectionVisibility::All,
        'settings' => ['autoplay' => true, 'interval_seconds' => 5],
    ]);

    ContentSectionItem::create([
        'section_id' => $section->id,
        'position' => 1,
        'desktop_media_id' => $media->id,
        'settings' => ['title' => 'Big Discount', 'badge' => 'HOT'],
    ]);

    /** @var PageExportService $exporter */
    $exporter = app(PageExportService::class);
    $zipPath = $exporter->export($page);

    expect(file_exists($zipPath))->toBeTrue();

    // Verify ZIP contents
    $zip = new ZipArchive;
    expect($zip->open($zipPath))->toBeTrue();

    $manifestJson = $zip->getFromName('manifest.json');
    expect($manifestJson)->not->toBeFalse();

    $manifest = json_decode($manifestJson, true);
    expect($manifest['page']['title'])->toBe('Festive Mega Sale')
        ->and($manifest['page']['slug'])->toBe('festive-mega-sale')
        ->and($manifest['sections'])->toHaveCount(1)
        ->and($manifest['sections'][0]['type'])->toBe('hero_carousel')
        ->and($manifest['sections'][0]['items'])->toHaveCount(1);

    // Verify image was bundled into the archive
    $mediaRef = $manifest['sections'][0]['items'][0]['desktop_media_ref'];
    expect($mediaRef)->not->toBeNull()
        ->and($zip->getFromName($mediaRef))->toBe($imageContent);

    $zip->close();
    @unlink($zipPath);
});

test('export endpoint requires pages.manage permission and downloads zip file', function () {
    $page = ContentPage::create([
        'title' => 'Exportable Page',
        'slug' => 'exportable-page',
        'type' => PageType::Landing,
        'status' => PageStatus::Draft,
    ]);

    $admin = Admin::factory()->create();

    // Without permission -> 403
    $this->actingAs($admin, 'admin')
        ->get(route('admin.pages.export', ['page' => $page->id]))
        ->assertForbidden();

    // With pages.manage -> 200 with zip download
    $admin->givePermissionTo(AdminPermissions::PAGES_MANAGE);

    $response = $this->withoutExceptionHandling()
        ->actingAs($admin, 'admin')
        ->get(route('admin.pages.export', ['page' => $page->id]));

    $response->assertOk()
        ->assertHeader('content-type', 'application/zip');
});

test('importing a page bundle deduplicates existing media and creates imported version snapshot', function () {
    // 1. Create an existing media file in local library
    $existingImageBytes = tinyPng(1);
    Storage::disk('public')->put('content-media/existing.png', $existingImageBytes);

    $existingMedia = ContentMedia::create([
        'filename' => 'existing.png',
        'disk' => 'public',
        'path' => 'content-media/existing.png',
        'mime_type' => 'image/png',
        'size_bytes' => strlen($existingImageBytes),
        'width' => 800,
        'height' => 600,
        'alt_text' => 'Pre-existing media',
    ]);

    // 2. Prepare an export archive containing:
    //    - Image 1: identical to existingMedia (should be deduplicated)
    //    - Image 2: brand new image (should be stored as new ContentMedia)
    $newImageBytes = tinyPng(2);

    $tempZip = tempnam(sys_get_temp_dir(), 'import_test_').'.zip';
    $zip = new ZipArchive;
    $zip->open($tempZip, ZipArchive::CREATE);

    $zip->addFromString('media/img_existing.webp', $existingImageBytes);
    $zip->addFromString('media/img_new.webp', $newImageBytes);

    $manifest = [
        'schema_version' => 1,
        'exported_at' => now()->toIso8601String(),
        'page' => [
            'title' => 'Imported Showcase Page',
            'slug' => 'showcase-page',
            'type' => 'landing',
            'seo_title' => 'Showcase Page Title',
            'seo_description' => 'Showcase Page Description',
        ],
        'sections' => [
            [
                'type' => 'hero_carousel',
                'schema_version' => 1,
                'position' => 1,
                'visibility' => 'all',
                'items' => [
                    [
                        'position' => 1,
                        'desktop_media_ref' => 'media/img_existing.webp',
                        'mobile_media_ref' => 'media/img_new.webp',
                        'settings' => ['title' => 'Dual Media Item'],
                    ],
                ],
            ],
        ],
        'media_map' => [
            'media/img_existing.webp' => [
                'sha256' => hash('sha256', $existingImageBytes),
                'filename' => 'img_existing.webp',
                'mime_type' => 'image/webp',
                'width' => 800,
                'height' => 600,
                'size_bytes' => strlen($existingImageBytes),
            ],
            'media/img_new.webp' => [
                'sha256' => hash('sha256', $newImageBytes),
                'filename' => 'img_new.webp',
                'mime_type' => 'image/webp',
                'width' => 600,
                'height' => 400,
                'size_bytes' => strlen($newImageBytes),
            ],
        ],
    ];

    $zip->addFromString('manifest.json', json_encode($manifest));
    $zip->close();

    $uploadedFile = new UploadedFile($tempZip, 'showcase-bundle.zip', 'application/zip', null, true);

    /** @var PageImportService $importer */
    $importer = app(PageImportService::class);
    $result = $importer->import($uploadedFile, null, null, true);

    expect($result->page->slug)->toBe('showcase-page')
        ->and($result->reusedMediaCount)->toBe(1)
        ->and($result->importedMediaCount)->toBe(1)
        ->and($result->version->snapshot['source'])->toBe('imported')
        ->and($result->version->snapshot['imported_from'])->toBe('showcase-bundle.zip');

    // Verify sections draft was created with remapped media IDs
    $section = ContentSection::where('page_id', $result->page->id)->first();
    expect($section)->not->toBeNull();

    $item = $section->items()->first();
    expect($item->desktop_media_id)->toBe($existingMedia->id) // Reused existing ID!
        ->and($item->mobile_media_id)->not->toBe($existingMedia->id)
        ->and($item->mobile_media_id)->not->toBeNull(); // Newly imported media record

    $newMediaRecord = ContentMedia::find($item->mobile_media_id);
    expect($newMediaRecord)->not->toBeNull()
        ->and($newMediaRecord->filename)->toBe('img_new.webp');

    @unlink($tempZip);
});

test('making an imported version live directly publishes it, demotes older home, and invalidates cache', function () {
    /** @var PagePublishService $publisher */
    $publisher = app(PagePublishService::class);

    // Create current published homepage
    $oldHome = ContentPage::create([
        'title' => 'Old Homepage',
        'slug' => 'old-home',
        'type' => PageType::Home,
        'status' => PageStatus::Published,
    ]);

    // Create new homepage with an imported version snapshot
    $newHome = ContentPage::create([
        'title' => 'New Modern Homepage',
        'slug' => 'new-home',
        'type' => PageType::Home,
        'status' => PageStatus::Draft,
    ]);

    $importedVersion = ContentPageVersion::create([
        'page_id' => $newHome->id,
        'version_number' => 1,
        'snapshot' => [
            'page' => ['slug' => 'new-home', 'title' => 'New Modern Homepage'],
            'sections' => [
                [
                    'type' => 'rich_text',
                    'schema_version' => 1,
                    'position' => 1,
                    'visibility' => 'all',
                    'settings' => ['content_markdown' => '# Welcome to New Khilauna Store'],
                    'items' => [],
                ],
            ],
            'source' => 'imported',
            'imported_from' => 'homepage_bundle.zip',
        ],
    ]);

    // Set a cache entry for newHome
    $cacheKey = PageResolver::cacheKey($newHome->slug);
    Cache::put($cacheKey, ['cached' => true], 3600);
    expect(Cache::has($cacheKey))->toBeTrue();

    // Call publishVersion
    $liveVersion = $publisher->publishVersion($newHome, $importedVersion);

    $oldHome->refresh();
    $newHome->refresh();

    // Old home should be demoted to draft
    expect($oldHome->status)->toBe(PageStatus::Draft);

    // The imported version is restored into the draft and published as the next version
    expect($newHome->status)->toBe(PageStatus::Published)
        ->and($liveVersion->version_number)->toBe(2)
        ->and($newHome->published_version_id)->toBe($liveVersion->id)
        ->and($liveVersion->snapshot['sections'][0]['settings']['content_markdown'])->toBe('# Welcome to New Khilauna Store')
        ->and(Cache::has($cacheKey))->toBeFalse();

    // Draft sections should be synced to the version snapshot
    $liveSection = ContentSection::where('page_id', $newHome->id)->first();
    expect($liveSection)->not->toBeNull()
        ->and($liveSection->settings['content_markdown'])->toBe('# Welcome to New Khilauna Store');
});

test('admin can import page bundle via livewire pages index component', function () {
    $admin = Admin::factory()->create();
    $admin->givePermissionTo(AdminPermissions::PAGES_VIEW);
    $admin->givePermissionTo(AdminPermissions::PAGES_MANAGE);

    // Create minimal valid zip
    $tempZip = tempnam(sys_get_temp_dir(), 'lw_import_').'.zip';
    $zip = new ZipArchive;
    $zip->open($tempZip, ZipArchive::CREATE);
    $zip->addFromString('manifest.json', json_encode([
        'schema_version' => 1,
        'page' => ['title' => 'Imported via Livewire', 'slug' => 'imported-via-livewire', 'type' => 'landing'],
        'sections' => [],
        'media_map' => [],
    ]));
    $zip->close();

    $file = UploadedFile::fake()->createWithContent('bundle.zip', (string) file_get_contents($tempZip));

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.content.pages-index')
        ->set('importFile', $file)
        ->call('importPage')
        ->assertHasNoErrors()
        ->assertSet('showImportModal', false);

    expect(ContentPage::where('slug', 'imported-via-livewire')->exists())->toBeTrue();

    @unlink($tempZip);
});

/**
 * A real PNG; different widths give different files.
 */
function tinyPng(int $width): string
{
    $image = imagecreatetruecolor($width, 1);
    ob_start();
    imagepng($image);
    $bytes = (string) ob_get_clean();
    imagedestroy($image);

    return $bytes;
}

/**
 * Rewrite a bundle's manifest in place.
 */
function rewriteManifest(string $zipPath, callable $change): void
{
    $zip = new ZipArchive;
    $zip->open($zipPath);
    $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
    $zip->addFromString('manifest.json', json_encode($change($manifest)));
    $zip->close();
}

test('links are matched by slug and UPID on the importing install, not by the exporting install\'s ids', function () {
    $product = makeSearchableProduct(['title' => 'Moon Lamp', 'brand' => 'Glowco', 'category' => 'Lamps']);
    $category = Category::where('slug', 'lamps')->firstOrFail();
    $brand = Brand::where('slug', 'glowco')->firstOrFail();

    $page = ContentPage::create(['title' => 'Promo', 'slug' => 'promo', 'type' => PageType::Landing, 'status' => PageStatus::Draft]);
    $section = ContentSection::create([
        'page_id' => $page->id, 'type' => 'image_tile_grid', 'schema_version' => 1, 'position' => 1,
        'visibility' => SectionVisibility::All, 'settings' => [],
    ]);
    foreach ([[LinkType::Category, $category->id], [LinkType::Brand, $brand->id], [LinkType::Product, $product->id], [LinkType::Category, null]] as $n => [$type, $id]) {
        ContentSectionItem::create(['section_id' => $section->id, 'position' => $n + 1, 'link_type' => $type, 'link_id' => $id === null ? 'gone-category' : (string) $id, 'settings' => []]);
    }

    $zipPath = app(PageExportService::class)->export($page);

    // On another install the same records have other ids
    rewriteManifest($zipPath, function (array $manifest) {
        foreach ($manifest['sections'][0]['items'] as &$item) {
            $item['link_id'] = '99999';
        }
        $manifest['sections'][0]['items'][3]['link_ref'] = ['slug' => 'gone-category'];

        return $manifest;
    });

    $result = app(PageImportService::class)->import($zipPath, $page);
    $items = ContentSection::where('page_id', $page->id)->first()->items;

    expect($items->pluck('link_id')->all())->toBe([(string) $category->id, (string) $brand->id, (string) $product->id, 'gone-category'])
        ->and($result->warnings)->toHaveCount(1)
        ->and($result->warnings[0])->toContain('gone-category');

    @unlink($zipPath);
});

test('files that are not real images are never written to storage, whatever their name says', function () {
    $tempZip = tempnam(sys_get_temp_dir(), 'import_bad_').'.zip';
    $zip = new ZipArchive;
    $zip->open($tempZip, ZipArchive::CREATE);
    $zip->addFromString('media/shell.php', '<?php system($_GET["c"]);');
    $zip->addFromString('manifest.json', json_encode([
        'schema_version' => 1,
        'page' => ['title' => 'Bad', 'slug' => 'bad-bundle', 'type' => 'landing'],
        'sections' => [
            ['type' => 'hero_carousel', 'items' => [['position' => 1, 'desktop_media_ref' => 'media/shell.php']]],
            ['type' => 'made_up_section', 'items' => []],
        ],
        'media_map' => ['media/shell.php' => ['filename' => 'shell.php', 'mime_type' => 'image/webp']],
    ]));
    $zip->close();

    $result = app(PageImportService::class)->import($tempZip);

    expect(ContentMedia::count())->toBe(0)
        ->and(Storage::disk('public')->allFiles('content-media'))->toBe([])
        ->and($result->sectionsCount)->toBe(1)
        ->and($result->warnings)->toHaveCount(2);

    $item = ContentSection::where('page_id', $result->page->id)->first()->items()->first();
    expect($item->desktop_media_id)->toBeNull();

    @unlink($tempZip);
});

test('a real image is stored under its true type and reused on a second import', function () {
    $pngBytes = tinyPng(4);

    $tempZip = tempnam(sys_get_temp_dir(), 'import_png_').'.zip';
    $zip = new ZipArchive;
    $zip->open($tempZip, ZipArchive::CREATE);
    // Named .webp, but the bytes are a PNG
    $zip->addFromString('media/media_7.webp', $pngBytes);
    $zip->addFromString('manifest.json', json_encode([
        'schema_version' => 1,
        'page' => ['title' => 'Png', 'slug' => 'png-bundle', 'type' => 'landing', 'seo_title' => 'Imported SEO'],
        'sections' => [['type' => 'hero_carousel', 'items' => [['position' => 1, 'desktop_media_ref' => 'media/media_7.webp']]]],
        'media_map' => ['media/media_7.webp' => ['filename' => 'hero.webp', 'alt_text' => 'Hero']],
    ]));
    $zip->close();

    $first = app(PageImportService::class)->import($tempZip);
    $second = app(PageImportService::class)->import($tempZip);

    $media = ContentMedia::sole();
    expect($media->path)->toEndWith('.png')
        ->and($media->mime_type)->toBe('image/png')
        ->and($media->width)->toBe(4)
        ->and($media->height)->toBe(1)
        ->and($first->importedMediaCount)->toBe(1)
        ->and($second->reusedMediaCount)->toBe(1)
        ->and($second->version->version_number)->toBe(2)
        ->and($second->page->fresh()->seo_title)->toBe('Imported SEO');

    @unlink($tempZip);
});

test('an admin without pages.manage does not see the export link', function () {
    $admin = Admin::factory()->create();
    $admin->givePermissionTo(AdminPermissions::PAGES_VIEW);
    ContentPage::create(['title' => 'Viewable', 'slug' => 'viewable', 'type' => PageType::Landing, 'status' => PageStatus::Draft]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.content.pages-index')
        ->assertDontSee(route('admin.pages.export', ['page' => ContentPage::sole()->id]));
});
