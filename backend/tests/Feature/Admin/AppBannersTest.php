<?php

use App\Content\Enums\AppBannerLinkType;
use App\Content\Models\AppBanner;
use App\Content\Models\ContentMedia;
use App\Content\Services\AppBannerService;
use App\Content\Services\MediaUploadService;
use App\Enums\ProductQcStatus;
use App\Models\Admin;
use App\Models\Category;
use App\Models\Product;
use App\Support\AdminPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Artisan::call('permissions:sync');
    Storage::fake('public');
    config(['catalog.declarations_required_from' => null]);
    CarbonImmutable::setTestNow('2026-12-10 06:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function bannerMedia(): ContentMedia
{
    return ContentMedia::query()->create([
        'filename' => 'banner.jpg',
        'disk' => 'public',
        'path' => 'content-media/banner-'.Str::random(6).'.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 1000,
        'width' => 1200,
        'height' => 540,
        'alt_text' => 'Banner',
    ]);
}

/** @param  array<string, mixed>  $overrides */
function makeBanner(array $overrides = []): AppBanner
{
    static $order = 0;

    return AppBanner::query()->create([
        'content_media_id' => bannerMedia()->id,
        'alt_text' => 'Sweets sale',
        'link_type' => AppBannerLinkType::Search,
        'link_value' => 'sweets',
        'sort_order' => ++$order,
        'is_active' => true,
        ...$overrides,
    ]);
}

function bannerAdmin(array $permissions): Admin
{
    $admin = Admin::factory()->create();
    $role = Role::findOrCreate('Banner Test Role '.implode('-', $permissions), 'admin');
    $role->syncPermissions($permissions);
    $admin->assignRole($role);

    return $admin;
}

/** @return array{product: Product, storeId: string} */
function bannerShop(): array
{
    $product = makeSearchableProduct();

    return ['product' => $product, 'storeId' => $product->variants()->firstOrFail()->listings()->firstOrFail()->store_id];
}

function homeSections(string $storeId): array
{
    return test()->withHeader('X-Store-Id', $storeId)->getJson('/api/v1/customer/home')->assertOk()->json('data.sections');
}

test('only banners inside their dates and switched on reach the app home, first and in order', function (): void {
    ['storeId' => $storeId] = bannerShop();

    $second = makeBanner(['alt_text' => 'Second', 'sort_order' => 20]);
    $first = makeBanner(['alt_text' => 'First', 'sort_order' => 10, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
    makeBanner(['alt_text' => 'Not yet', 'starts_at' => now()->addHour()]);
    makeBanner(['alt_text' => 'Over', 'ends_at' => now()->subMinute()]);
    makeBanner(['alt_text' => 'Off', 'is_active' => false]);

    $sections = homeSections($storeId);

    expect($sections[0]['type'])->toBe('banners')
        ->and(array_column(array_column($sections[0]['items'], 'image'), 'alt'))->toBe(['First', 'Second'])
        ->and($sections[0]['items'][0]['link'])->toBe(['type' => 'search', 'query' => 'sweets']);

    // At the end date it goes away.
    CarbonImmutable::setTestNow(now()->addDay());
    expect(array_column(array_column(homeSections($storeId)[0]['items'], 'image'), 'alt'))->toBe(['Not yet', 'Second']);
});

test('no banners means no banner section', function (): void {
    ['storeId' => $storeId] = bannerShop();
    makeBanner(['is_active' => false]);

    expect(collect(homeSections($storeId))->pluck('type'))->not->toContain('banners');
});

test('at most eight banners show', function (): void {
    ['storeId' => $storeId] = bannerShop();
    foreach (range(1, 10) as $i) {
        makeBanner(['alt_text' => "B{$i}"]);
    }

    expect(homeSections($storeId)[0]['items'])->toHaveCount(AppBannerService::MAX_ON_HOME);
});

test('banners linking to a product or category the store does not show are skipped', function (): void {
    ['product' => $product, 'storeId' => $storeId] = bannerShop();
    $other = Product::query()->create([
        'vertical_id' => $product->vertical_id,
        'brand_id' => $product->brand_id,
        'title' => 'Not sold here',
        'slug' => 'not-sold-here',
        'description' => 'x',
        'highlights' => [],
        'qc_status' => ProductQcStatus::Approved,
    ]);
    $category = $product->vertical->category;
    $emptyCategory = Category::query()->create(['name' => 'Empty aisle']);

    makeBanner(['alt_text' => 'Sold product', 'link_type' => AppBannerLinkType::Product, 'link_value' => (string) $product->id]);
    makeBanner(['alt_text' => 'Unsold product', 'link_type' => AppBannerLinkType::Product, 'link_value' => (string) $other->id]);
    makeBanner(['alt_text' => 'Live category', 'link_type' => AppBannerLinkType::Category, 'link_value' => (string) $category->id]);
    makeBanner(['alt_text' => 'Empty category', 'link_type' => AppBannerLinkType::Category, 'link_value' => (string) $emptyCategory->id]);

    $items = homeSections($storeId)[0]['items'];

    expect(array_column(array_column($items, 'image'), 'alt'))->toBe(['Sold product', 'Live category'])
        ->and($items[0]['link'])->toBe(['type' => 'product', 'productId' => (string) $product->id])
        ->and($items[1]['link'])->toBe(['type' => 'category', 'categoryId' => (string) $category->id]);
});

test('banner links are checked when saving: https only, real category and product', function (): void {
    $service = app(AppBannerService::class);
    $media = bannerMedia();
    $base = ['content_media_id' => $media->id, 'alt_text' => 'A', 'starts_at' => null, 'ends_at' => null, 'is_active' => true];

    expect(fn () => $service->save([...$base, 'link_type' => 'url', 'link_value' => 'http://example.com']))->toThrow(ValidationException::class)
        ->and(fn () => $service->save([...$base, 'link_type' => 'url', 'link_value' => 'javascript:alert(1)']))->toThrow(ValidationException::class)
        ->and(fn () => $service->save([...$base, 'link_type' => 'category', 'link_value' => '999999']))->toThrow(ValidationException::class)
        ->and(fn () => $service->save([...$base, 'link_type' => 'product', 'link_value' => '999999']))->toThrow(ValidationException::class)
        ->and(fn () => $service->save([...$base, 'link_type' => 'collection', 'link_value' => 'made-up']))->toThrow(ValidationException::class);

    $ok = $service->save([...$base, 'link_type' => 'url', 'link_value' => 'https://example.com/offer']);
    expect($ok->link_type)->toBe(AppBannerLinkType::Url);
});

test('banner dates are read as IST and stored in UTC, and the end must follow the start', function (): void {
    $service = app(AppBannerService::class);
    $base = ['content_media_id' => bannerMedia()->id, 'alt_text' => 'A', 'link_type' => 'search', 'link_value' => 'milk', 'is_active' => true];

    $banner = $service->save([...$base, 'starts_at' => '2026-12-20T09:30', 'ends_at' => '2026-12-21T09:30']);
    expect($banner->fresh()->starts_at->utc()->format('Y-m-d H:i'))->toBe('2026-12-20 04:00');

    expect(fn () => $service->save([...$base, 'starts_at' => '2026-12-21T09:30', 'ends_at' => '2026-12-20T09:30']))->toThrow(ValidationException::class);
});

test('admin can add, reorder, switch off and delete banners', function (): void {
    CarbonImmutable::setTestNow(); // Livewire's temporary uploads are checked against the real clock.
    $admin = bannerAdmin([AdminPermissions::PAGES_VIEW, AdminPermissions::PAGES_MANAGE]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.content.app-banners')
        ->call('create')
        ->set('upload', UploadedFile::fake()->image('diwali.jpg', 1200, 540))
        ->set('alt_text', 'Diwali sweets')
        ->set('link_type', 'search')
        ->set('link_value', 'sweets')
        ->call('save')
        ->assertHasNoErrors();

    $first = AppBanner::query()->sole();
    expect($first->alt_text)->toBe('Diwali sweets')
        ->and(Storage::disk('public')->exists($first->media->path))->toBeTrue();

    $second = makeBanner(['alt_text' => 'Second', 'sort_order' => $first->sort_order + 1]);

    $component = Livewire::actingAs($admin, 'admin')->test('pages::admin.content.app-banners');
    $component->call('move', $second->id, -1);
    expect(AppBanner::query()->orderBy('sort_order')->pluck('id')->all())->toBe([$second->id, $first->id]);

    $component->call('toggle', $first->id);
    expect($first->fresh()->is_active)->toBeFalse();

    // An image in use can't be deleted from the media library.
    expect(fn () => app(MediaUploadService::class)->delete($first->media))->toThrow(DomainException::class);

    $component->call('delete', $first->id);
    expect(AppBanner::query()->whereKey($first->id)->exists())->toBeFalse();
});

test('a far-off image shape gets a warning', function (): void {
    $service = app(AppBannerService::class);

    expect($service->shapeWarning(1200, 540))->toBeNull()
        ->and($service->shapeWarning(1000, 1000))->toContain('1200 x 540');
});

test('without the manage permission banners can be seen but not changed', function (): void {
    $viewer = bannerAdmin([AdminPermissions::PAGES_VIEW]);
    $banner = makeBanner();

    $this->actingAs($viewer, 'admin')->get(route('admin.app-banners.index'))->assertOk()->assertSee('Sweets sale');

    Livewire::actingAs($viewer, 'admin')->test('pages::admin.content.app-banners')->call('create')->assertForbidden();
    Livewire::actingAs($viewer, 'admin')->test('pages::admin.content.app-banners')->call('delete', $banner->id)->assertForbidden();
    expect(AppBanner::query()->whereKey($banner->id)->exists())->toBeTrue();

    $nobody = bannerAdmin([AdminPermissions::BRANDING_VIEW]);
    $this->actingAs($nobody, 'admin')->get(route('admin.app-banners.index'))->assertForbidden();
});
