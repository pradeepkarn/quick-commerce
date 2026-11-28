<?php

use App\CatalogImport\Sources\OriginItemsSource;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * A small copy of originitems.com's tables (only the columns the source reads) on an in-memory SQLite connection.
 */
function originItemsSource(array $images = [], array $config = []): OriginItemsSource
{
    config(['database.connections.originitems_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    DB::purge('originitems_test');
    $schema = Schema::connection('originitems_test');

    $schema->create('vendors', fn (Blueprint $t) => [$t->id(), $t->string('name')]);
    $schema->create('pages', fn (Blueprint $t) => [$t->id(), $t->unsignedBigInteger('page_id')->default(0), $t->string('title'), $t->string('page_group'), $t->timestamp('deleted_at')->nullable()]);
    $schema->create('products', function (Blueprint $t) {
        $t->id();
        foreach (['vendor_id', 'brand_id', 'is_active', 'status', 'stock'] as $c) {
            $t->integer($c)->nullable();
        }
        foreach (['title', 'sku', 'hsn'] as $c) {
            $t->string($c)->nullable();
        }
        $t->text('description')->nullable();
        foreach (['mrp', 'price', 'weight', 'l', 'b', 'h', 'gst'] as $c) {
            $t->decimal($c, 10, 3)->nullable();
        }
        $t->timestamp('deleted_at')->nullable();
    });
    $schema->create('product_category_mappings', fn (Blueprint $t) => [$t->id(), $t->integer('category_id'), $t->integer('product_id'), $t->integer('status'), $t->integer('display_order')->default(0)]);
    $schema->create('product_media', fn (Blueprint $t) => [$t->id(), $t->integer('product_id'), $t->string('url'), $t->integer('is_main'), $t->integer('display_order')]);

    $db = DB::connection('originitems_test');
    $db->table('vendors')->insert([['id' => 4, 'name' => 'Giftkidukan']]);
    $db->table('pages')->insert([
        ['id' => 90, 'page_id' => 0, 'title' => 'Giftkidukaan', 'page_group' => 'brand'],
        ['id' => 8, 'page_id' => 0, 'title' => 'Home Decor', 'page_group' => 'product-category'],
        ['id' => 77, 'page_id' => 8, 'title' => 'Table Lamps', 'page_group' => 'product-category'],
        ['id' => 500, 'page_id' => 0, 'title' => 'About us', 'page_group' => 'page'],
    ]);
    $db->table('products')->insert([
        ['id' => 61, 'vendor_id' => 4, 'brand_id' => 90, 'is_active' => 1, 'status' => 1, 'stock' => 12, 'title' => 'Tanjiro Lamp', 'sku' => 'GKD10061', 'hsn' => '94051100',
            'description' => '<div><h3>3D Illusion Tanjiro Lamp</h3><ul><li><strong>Striking design:</strong> laser&#8209;etched acrylic.</li><li>Warm light</li></ul></div>',
            'mrp' => 1499, 'price' => 491.5, 'weight' => 0.4, 'l' => 11, 'b' => 11, 'h' => 22, 'gst' => 18],
        ['id' => 62, 'vendor_id' => 4, 'brand_id' => 90, 'is_active' => 0, 'status' => 1, 'stock' => 5, 'title' => 'Old Lamp', 'sku' => 'GKD10062', 'hsn' => null,
            'description' => 'Old Lamp', 'mrp' => 100, 'price' => 150, 'weight' => 0, 'l' => 0, 'b' => 0, 'h' => 0, 'gst' => null],
    ]);
    $db->table('product_category_mappings')->insert([['category_id' => 77, 'product_id' => 61, 'status' => 1], ['category_id' => 77, 'product_id' => 62, 'status' => 1]]);
    $db->table('product_media')->insert($images ?: [
        ['product_id' => 61, 'url' => 'uploads/media/sellers/4/products/GKD10061-1.webp', 'is_main' => 0, 'display_order' => 1],
        ['product_id' => 61, 'url' => 'uploads/media/sellers/4/products/GKD10061-0.webp', 'is_main' => 1, 'display_order' => 0],
        ['product_id' => 61, 'url' => 'uploads/media/sellers/4/products/GKD10061-thumbnail.webp', 'is_main' => 0, 'display_order' => 2],
    ]);

    return new OriginItemsSource([
        'connection' => 'originitems_test',
        'images' => ['local_root' => null, 'base_url' => 'https://www.originitems.com/public', 'skip_suffixes' => ['-thumbnail']],
        ...$config,
    ]);
}

test('products are read in this project\'s units, with HTML bullets as highlights', function () {
    $products = collect(originItemsSource()->products())->keyBy('externalId');
    $lamp = $products['61'];

    expect($lamp->sku)->toBe('GKD10061')
        ->and($lamp->sellerId)->toBe('4')
        ->and($lamp->brandId)->toBe('90')
        ->and($lamp->categoryIds)->toBe(['77'])
        ->and($lamp->pricePaise)->toBe(49150)
        ->and($lamp->mrpPaise)->toBe(149900)
        ->and($lamp->stock)->toBe(12)
        ->and($lamp->weightKg)->toBe(0.4)
        ->and($lamp->dimensionsCm)->toBe(['length' => 11.0, 'width' => 11.0, 'height' => 22.0])
        ->and($lamp->hsn)->toBe('94051100')
        ->and($lamp->gstRate)->toBe(18.0)
        ->and($lamp->isActive)->toBeTrue()
        ->and($lamp->highlights)->toBe(['Striking design: laser‑etched acrylic.', 'Warm light'])
        ->and($lamp->description)->toBe('3D Illusion Tanjiro Lamp')
        // Thumbnails are skipped
        ->and(collect($lamp->images)->pluck('path')->all())->toBe([
            'uploads/media/sellers/4/products/GKD10061-0.webp',
            'uploads/media/sellers/4/products/GKD10061-1.webp',
        ])
        ->and($lamp->images[0]->isPrimary)->toBeTrue();
});

test('a description that only repeats the title is dropped, and an MRP below the price is raised to it', function () {
    $old = collect(originItemsSource()->products())->keyBy('externalId')['62'];

    expect($old->description)->toBeNull()
        ->and($old->highlights)->toBe([])
        ->and($old->isActive)->toBeFalse()
        ->and($old->mrpPaise)->toBe($old->pricePaise)
        ->and($old->weightKg)->toBeNull()
        ->and($old->dimensionsCm)->toBeNull();
});

test('brands, the category tree and sellers come from vendors and pages', function () {
    $source = originItemsSource();

    expect(collect($source->brands())->map(fn ($b) => [$b->externalId, $b->name])->all())->toBe([['90', 'Giftkidukaan']])
        ->and(collect($source->categories())->map(fn ($c) => [$c->externalId, $c->name, $c->parentId])->all())->toBe([['8', 'Home Decor', null], ['77', 'Table Lamps', '8']])
        ->and(collect($source->sellers())->map(fn ($s) => [$s->externalId, $s->name])->all())->toBe([['4', 'Giftkidukan']]);
});

test('images missing on this machine are downloaded from the live site', function () {
    Http::fake(['www.originitems.com/*' => Http::response('image-bytes', 200)]);
    $image = collect(originItemsSource()->products())->first()->images[0];
    $source = originItemsSource();

    expect($source->imageContents($image))->toBe('image-bytes');
    Http::assertSent(fn ($request) => $request->url() === 'https://www.originitems.com/public/uploads/media/sellers/4/products/GKD10061-0.webp');
});

test('the content file replaces product text and holds listed SKUs back from sale', function () {
    $file = tempnam(sys_get_temp_dir(), 'content').'.php';
    file_put_contents($file, '<?php return '.var_export([
        'products' => ['GKD10061' => ['title' => 'Tanjiro Kamado Night Lamp', 'description' => 'Clean text.', 'highlights' => ['Warm white light']]],
        'hidden' => ['GKD10061'],
    ], true).';');

    $product = collect(originItemsSource(config: ['content' => $file])->products())->firstWhere('sku', 'GKD10061');

    expect($product->title)->toBe('Tanjiro Kamado Night Lamp')
        ->and($product->description)->toBe('Clean text.')
        ->and($product->highlights)->toBe(['Warm white light'])
        ->and($product->isActive)->toBeFalse();

    // Without the file, the source text is used as it is
    $plain = collect(originItemsSource()->products())->firstWhere('sku', 'GKD10061');
    expect($plain->title)->toBe('Tanjiro Lamp')->and($plain->isActive)->toBeTrue();

    @unlink($file);
});

test('the project content file gives clean text to products it does not hold back', function () {
    $content = require database_path('data/originitems-content.php');

    expect(array_intersect(array_keys($content['products']), $content['hidden']))->toBe([]);
    foreach ($content['products'] as $sku => $text) {
        expect($text['title'])->not->toBeEmpty()->and(mb_strlen($text['title']))->toBeLessThanOrEqual(150)
            ->and($text['description'])->not->toBeEmpty()
            ->and($text['highlights'])->not->toBeEmpty();
    }
});
