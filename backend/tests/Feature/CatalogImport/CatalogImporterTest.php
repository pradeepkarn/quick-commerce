<?php

use App\CatalogImport\Contracts\CatalogSource;
use App\CatalogImport\DTOs\SourceBrand;
use App\CatalogImport\DTOs\SourceCategory;
use App\CatalogImport\DTOs\SourceImage;
use App\CatalogImport\DTOs\SourceProduct;
use App\CatalogImport\DTOs\SourceSeller;
use App\CatalogImport\Models\CatalogImportLink;
use App\CatalogImport\Models\CatalogImportRun;
use App\CatalogImport\Services\CatalogImporter;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SellerProfile;
use App\Models\Vertical;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * An in-memory site: products are set per test; images are tiny PNGs unless their path says "missing".
 */
class FakeCatalogSource implements CatalogSource
{
    /** @param list<SourceProduct> $products */
    public function __construct(public array $products = []) {}

    public function key(): string
    {
        return 'fakesite';
    }

    public function sellers(): iterable
    {
        return [new SourceSeller('10', 'Toy Maker'), new SourceSeller('20', 'Unmapped Seller')];
    }

    public function brands(): iterable
    {
        return [new SourceBrand('5', 'Woodies')];
    }

    public function categories(): iterable
    {
        return [
            new SourceCategory('1', 'Toys and Games', null),
            new SourceCategory('2', 'Toys', '1'),
            new SourceCategory('3', 'Stacking Toy', '2'),
            new SourceCategory('4', 'Name Plates', null),
        ];
    }

    public function products(): iterable
    {
        return $this->products;
    }

    public function imageAvailable(SourceImage $image): bool
    {
        return ! str_contains($image->path, 'missing');
    }

    public function imageContents(SourceImage $image): ?string
    {
        if (str_contains($image->path, 'missing')) {
            return null;
        }

        $png = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($png);

        return (string) ob_get_clean();
    }
}

function fakeProduct(string $id, array $overrides = []): SourceProduct
{
    $values = array_merge([
        'externalId' => $id,
        'sku' => "SKU-{$id}",
        'title' => "Rainbow Stacker {$id}",
        'description' => 'Ten wooden rings.',
        'highlights' => ['Non-toxic paint'],
        'sellerId' => '10',
        'brandId' => '5',
        'categoryIds' => ['3'],
        'mrpPaise' => 99900,
        'pricePaise' => 59900,
        'stock' => 7,
        'weightKg' => 0.4,
        'dimensionsCm' => ['length' => 10.0, 'width' => 10.0, 'height' => 20.0],
        'hsn' => '95030030',
        'gstRate' => 5.0,
        'barcode' => null,
        'isActive' => true,
        'images' => [
            new SourceImage("{$id}-0", "uploads/{$id}-0.webp", true, 0),
            new SourceImage("{$id}-1", "uploads/{$id}-1.webp", false, 1),
        ],
    ], $overrides);

    return new SourceProduct(...$values);
}

function fakeMapping(array $overrides = []): array
{
    return array_replace_recursive([
        'sellers' => ['10' => 'toy-maker'],
        'brands' => [],
        'categories' => [
            '3' => ['hsn' => '95030030', 'gst' => 5, 'generic_name' => 'Stacking Toy'],
            '4' => ['hsn' => null, 'gst' => 18],
        ],
        'defaults' => ['qc_status' => 'approved', 'net_quantity' => 1, 'net_quantity_unit' => 'count', 'max_stock' => null],
    ], $overrides);
}

beforeEach(function () {
    Storage::fake('public');
    SellerProfile::factory()->create(['store_slug' => 'toy-maker', 'store_name' => 'Toy Maker', 'status' => SellerStatus::Approved]);
});

test('a dry run reports everything it would do and changes nothing', function () {
    $run = app(CatalogImporter::class)->run(new FakeCatalogSource([fakeProduct('1')]), fakeMapping(), apply: false);

    expect($run->status)->toBe(CatalogImportRun::STATUS_COMPLETED)
        ->and($run->mode)->toBe(CatalogImportRun::MODE_DRY_RUN)
        ->and($run->summary['product']['created'])->toBe(1)
        ->and($run->summary['image']['created'])->toBe(2)
        ->and(Product::count())->toBe(0)
        ->and(Brand::count())->toBe(0)
        ->and(Vertical::count())->toBe(0)
        ->and(CatalogImportLink::count())->toBe(0);

    Storage::disk('public')->assertDirectoryEmpty('product-images');
});

test('applying imports the product listed and ready to sell, with its category tree, tax and photos', function () {
    $run = app(CatalogImporter::class)->run(new FakeCatalogSource([fakeProduct('1')]), fakeMapping(), apply: true);

    $product = Product::with(['variants.listings', 'images', 'vertical.category.parent', 'brand'])->sole();
    $listing = $product->variants->sole()->listings->sole();

    expect($run->status)->toBe(CatalogImportRun::STATUS_COMPLETED)
        ->and($product->title)->toBe('Rainbow Stacker 1')
        ->and($product->qc_status)->toBe(ProductQcStatus::Approved)
        ->and($product->highlights)->toBe(['Non-toxic paint'])
        ->and($product->generic_name)->toBe('Stacking Toy')
        ->and($product->brand->name)->toBe('Woodies')
        // Source tree: parents become categories, the product's own category a vertical with the mapped tax
        ->and($product->vertical->name)->toBe('Stacking Toy')
        ->and($product->vertical->hsn_code)->toBe('95030030')
        ->and((float) $product->vertical->gst_rate)->toBe(5.0)
        ->and($product->vertical->category->name)->toBe('Toys')
        ->and($product->vertical->category->parent->name)->toBe('Toys and Games')
        // Listing in paise, live in the buy box
        ->and($listing->sku)->toBe('SKU-1')
        ->and((int) $listing->mrp)->toBe(99900)
        ->and((int) $listing->selling_price)->toBe(59900)
        ->and((int) $listing->stock)->toBe(7)
        ->and($product->fresh()->buy_box_listing_id)->toBe($listing->id)
        ->and($product->variants->sole()->dimensions)->toBe(['length' => 10, 'width' => 10, 'height' => 20])
        // Photos: the main one first and primary
        ->and($product->images)->toHaveCount(2)
        ->and($product->images->firstWhere('is_primary', true)->path)->toBe('product-images/fakesite/1-0.webp');

    Storage::disk('public')->assertExists('product-images/fakesite/1-0.webp');
});

test('running again updates what was imported instead of duplicating it', function () {
    $importer = app(CatalogImporter::class);
    $importer->run(new FakeCatalogSource([fakeProduct('1')]), fakeMapping(), apply: true);

    $second = $importer->run(new FakeCatalogSource([fakeProduct('1', ['pricePaise' => 49900, 'stock' => 3])]), fakeMapping(), apply: true);

    expect(Product::count())->toBe(1)
        ->and(Listing::count())->toBe(1)
        ->and(ProductImage::count())->toBe(2)
        ->and(Brand::count())->toBe(1)
        ->and(Vertical::count())->toBe(1)
        ->and((int) Listing::sole()->selling_price)->toBe(49900)
        ->and((int) Listing::sole()->stock)->toBe(3)
        ->and($second->summary['product'])->toBe(['updated' => 1]);

    $third = $importer->run(new FakeCatalogSource([fakeProduct('1', ['pricePaise' => 49900, 'stock' => 3])]), fakeMapping(), apply: true);
    expect($third->summary['product'])->toBe(['unchanged' => 1]);
});

test('a product already listed by the same seller under the same SKU is adopted, not duplicated', function () {
    $existing = makeSearchableProduct(['title' => 'Hand-entered stacker']);
    Listing::query()->update(['sku' => 'SKU-1', 'seller_profile_id' => SellerProfile::where('store_slug', 'toy-maker')->value('id')]);

    app(CatalogImporter::class)->run(new FakeCatalogSource([fakeProduct('1')]), fakeMapping(), apply: true);

    expect(Product::count())->toBe(1)
        ->and(Product::sole()->id)->toBe($existing->id)
        ->and(Product::sole()->title)->toBe('Rainbow Stacker 1');
});

test('unmapped sellers, missing tax data, inactive items and unreadable photos are reported and skipped', function () {
    $run = app(CatalogImporter::class)->run(new FakeCatalogSource([
        fakeProduct('1', ['sellerId' => '20']),
        fakeProduct('2', ['categoryIds' => ['4']]),
        fakeProduct('3', ['isActive' => false]),
        fakeProduct('4', ['images' => [new SourceImage('4-0', 'uploads/missing.webp', true, 0)]]),
    ]), fakeMapping(), apply: true);

    $messages = $run->entries()->whereIn('action', ['skipped', 'error'])->pluck('message')->implode("\n");

    expect(Product::count())->toBe(1)
        ->and(ProductImage::count())->toBe(0)
        ->and($messages)->toContain('"Unmapped Seller" is not mapped')
        ->and($messages)->toContain('"Name Plates" has no HSN code')
        ->and($messages)->toContain('inactive in the source')
        ->and($messages)->toContain('could not be read');
});

test('an unapproved or unknown seller is an error, not a silent skip', function () {
    $run = app(CatalogImporter::class)->run(new FakeCatalogSource([fakeProduct('1')]), fakeMapping(['sellers' => ['10' => 'nobody']]), apply: true);

    expect(Product::count())->toBe(0)
        ->and($run->entries()->where('action', 'error')->value('message'))->toContain('does not exist');
});

test('stock is capped when the mapping says so', function () {
    app(CatalogImporter::class)->run(new FakeCatalogSource([fakeProduct('1', ['stock' => 1000])]), fakeMapping(['defaults' => ['max_stock' => 25]]), apply: true);

    expect((int) Listing::sole()->stock)->toBe(25);
});

test('a rollback deletes everything an applied run created and forgets it', function () {
    $importer = app(CatalogImporter::class);
    $run = $importer->run(new FakeCatalogSource([fakeProduct('1'), fakeProduct('2')]), fakeMapping(), apply: true);

    $deleted = $importer->rollback($run);

    expect($deleted)->toBeGreaterThan(0)
        ->and(Product::count())->toBe(0)
        ->and(Listing::count())->toBe(0)
        ->and(ProductImage::count())->toBe(0)
        ->and(Vertical::count())->toBe(0)
        ->and(Category::count())->toBe(0)
        ->and(Brand::count())->toBe(0)
        ->and(CatalogImportLink::count())->toBe(0)
        ->and($run->fresh()->status)->toBe(CatalogImportRun::STATUS_ROLLED_BACK);

    Storage::disk('public')->assertMissing('product-images/fakesite/1-0.webp');

    // And it imports cleanly again afterwards
    $importer->run(new FakeCatalogSource([fakeProduct('1')]), fakeMapping(), apply: true);
    expect(Product::count())->toBe(1);
});

test('a dry run cannot be rolled back', function () {
    $importer = app(CatalogImporter::class);
    $run = $importer->run(new FakeCatalogSource([fakeProduct('1')]), fakeMapping(), apply: false);

    expect(fn () => $importer->rollback($run))->toThrow(RuntimeException::class);
});

test('renaming a brand in the mapping renames it on the next run and moves product URLs, redirecting the old ones', function () {
    $importer = app(CatalogImporter::class);
    $importer->run(new FakeCatalogSource([fakeProduct('1')]), fakeMapping(), apply: true);

    $product = Product::sole();
    $oldSlug = $product->slug;
    $upid = $product->variants()->value('upid');
    expect($oldSlug)->toBe('woodies-rainbow-stacker-1');

    // The title already says "Rainbow", so the brand is not repeated in the URL
    $run = $importer->run(new FakeCatalogSource([fakeProduct('1')]), fakeMapping(['brands' => ['5' => 'Rainbow']]), apply: true);

    expect(Brand::sole()->name)->toBe('Rainbow')
        ->and(Brand::sole()->slug)->toBe('rainbow')
        ->and(Product::sole()->slug)->toBe('rainbow-stacker-1')
        ->and($run->summary['brand'])->toBe(['updated' => 1])
        ->and($run->summary['product'])->toBe(['updated' => 1]);

    $this->get("/{$oldSlug}/p/{$upid}")->assertStatus(301)->assertRedirect(route('product.show', ['slug' => 'rainbow-stacker-1', 'upid' => $upid]));

    // Stable from then on
    expect($importer->run(new FakeCatalogSource([fakeProduct('1')]), fakeMapping(['brands' => ['5' => 'Rainbow']]), apply: true)->summary['product'])->toBe(['unchanged' => 1]);
});

test('a product the source withdraws is taken off sale, and comes back when it is active again', function () {
    $importer = app(CatalogImporter::class);
    $importer->run(new FakeCatalogSource([fakeProduct('1')]), fakeMapping(), apply: true);
    $product = Product::sole();
    expect($product->fresh()->buy_box_listing_id)->not->toBeNull();

    $withdrawn = $importer->run(new FakeCatalogSource([fakeProduct('1', ['isActive' => false])]), fakeMapping(), apply: true);

    expect(Listing::sole()->status)->toBe(ListingStatus::Inactive)
        ->and($product->fresh()->buy_box_listing_id)->toBeNull()
        ->and(Product::count())->toBe(1)
        ->and($withdrawn->summary['product'])->toBe(['updated' => 1]);

    $importer->run(new FakeCatalogSource([fakeProduct('1')]), fakeMapping(), apply: true);
    expect(Listing::sole()->status)->toBe(ListingStatus::Active)
        ->and($product->fresh()->buy_box_listing_id)->not->toBeNull();
});
