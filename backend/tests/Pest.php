<?php

use App\Enums\BrandStatus;
use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Exports\DTOs\ExportFilters;
use App\Exports\Enums\ExportStatus;
use App\Exports\Models\Export;
use App\Exports\Services\ExportService;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CustomerOrder;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\User;
use App\Models\Vertical;
use App\Services\CustomerApiTokenService;
use App\Services\UpidGenerator;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Tenancy\MerchantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * A filled, confirmed declaration form, for the seller pages that ask for one.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function validDeclaration(array $overrides = []): array
{
    return [
        'country_of_origin' => 'IN',
        'manufacturer_name' => 'Toy Works Pvt Ltd',
        'manufacturer_address' => 'Plot 42, MIDC Industrial Area, Mumbai 400093',
        'has_packer' => false,
        'packer_name' => '',
        'packer_address' => '',
        'importer_name' => '',
        'importer_address' => '',
        'consumer_care' => 'Toy Works, 1800 000 0000, care@toyworks.example',
        'bis_licence' => '',
        'confirmed' => true,
        ...$overrides,
    ];
}

/**
 * An approved product with one approved variant and an active listing from an
 * approved seller, so it has a buy box and is searchable.
 *
 * @param  array{title?: string, brand?: string, vertical?: string, category?: string, highlights?: array<int, string>, variant_attributes?: array<string, string>, selling_price?: int, mrp?: int, stock?: int}  $options
 */
function makeSearchableProduct(array $options = [], ?SellerProfile $seller = null, ?Store $store = null): Product
{
    $seller ??= SellerProfile::query()->where('status', SellerStatus::Approved)->first()
        ?? SellerProfile::factory()->create(['status' => SellerStatus::Approved]);

    $brandName = $options['brand'] ?? 'Acme';
    $brand = Brand::firstOrCreate(
        ['slug' => Str::slug($brandName)],
        ['name' => $brandName, 'status' => BrandStatus::Approved],
    );

    $categoryName = $options['category'] ?? 'Electronics';
    $category = Category::firstOrCreate(
        ['slug' => Str::slug($categoryName)],
        ['name' => $categoryName],
    );

    $verticalName = $options['vertical'] ?? 'Smartphone';
    $vertical = Vertical::firstOrCreate(
        ['slug' => Str::slug($verticalName)],
        ['category_id' => $category->id, 'name' => $verticalName, 'hsn_code' => '8517', 'gst_rate' => 18],
    );

    $title = $options['title'] ?? 'Test Product';
    $product = Product::create([
        'vertical_id' => $vertical->id,
        'brand_id' => $brand->id,
        'title' => $title,
        'slug' => Str::slug($title).'-'.Str::lower(Str::random(6)),
        'description' => 'Description',
        'highlights' => $options['highlights'] ?? [],
        'qc_status' => ProductQcStatus::Approved,
    ]);

    $variant = ProductVariant::create([
        'product_id' => $product->id,
        'upid' => UpidGenerator::generate(),
        'variant_attributes' => $options['variant_attributes'] ?? [],
        'qc_status' => VariantQcStatus::Approved,
    ]);

    Listing::create([
        'seller_profile_id' => $seller->id,
        'store_id' => ($store ?? testStore($seller->id))->id,
        'product_variant_id' => $variant->id,
        'sku' => 'SKU-'.Str::upper(Str::random(8)),
        'mrp' => $options['mrp'] ?? 150000,
        'selling_price' => $options['selling_price'] ?? 120000,
        'stock' => $options['stock'] ?? 10,
        'status' => ListingStatus::Active,
    ]);

    return $product->fresh();
}

/*
|--------------------------------------------------------------------------
| Exports (tests/Feature/Exports)
|--------------------------------------------------------------------------
*/

function exportingSeller(): User
{
    $user = User::factory()->create();
    SellerProfile::factory()->approved()->create(['user_id' => $user->id]);

    return $user->fresh();
}

/**
 * Queue a report for the seller (the queue is sync in tests, so it is built at once) and read the file back.
 *
 * @return array{export: Export, rows: list<array<string, string>>}
 */
function exportFor(User $seller, string $report, string $from, string $to, array $options = []): array
{
    $export = app(ExportService::class)->requestForSeller(
        $seller->sellerProfile->id,
        $seller->id,
        $report,
        ExportFilters::fromArray(['from' => $from, 'to' => $to, 'options' => $options]),
    )->fresh();

    $rows = [];
    if ($export->status === ExportStatus::Ready) {
        $contents = Storage::disk('local')->get($export->file_path);
        expect(str_starts_with($contents, "\xEF\xBB\xBF"))->toBeTrue();

        $lines = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), preg_split('/\R/', trim(substr($contents, 3))));
        $headings = array_shift($lines);
        $rows = array_map(fn ($line) => array_combine($headings, $line), $lines);
    }

    return ['export' => $export, 'rows' => $rows];
}

/**
 * A real-looking product photo for the add-product wizard's photos step, stored on a fake public disk.
 */
function wizardPhoto(string $name = 'photo.jpg'): UploadedFile
{
    Storage::fake('public');

    return UploadedFile::fake()->image($name, 800, 800);
}

/*
|--------------------------------------------------------------------------
| App orders (customer_orders) for tests that need an order to point at
|--------------------------------------------------------------------------
*/

/**
 * An app order of one item from $seller (a listing is made for it). $status 'delivered' also sets delivered_at.
 */
function appTestOrder(User $customer, ?SellerProfile $seller = null, string $status = 'placed', ?string $number = null, ?int $variantId = null, int $price = 50000, ?Store $store = null): CustomerOrder
{
    $seller ??= SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $store ??= testStore($seller->id);
    if ($variantId === null) {
        $product = makeSearchableProduct(['title' => 'Test item '.Str::random(4), 'selling_price' => $price, 'mrp' => $price], $seller, $store);
        $variantId = (int) $product->variants()->firstOrFail()->id;
    }
    $variant = ProductVariant::query()->with('product')->findOrFail($variantId);
    $listing = Listing::query()->where('product_variant_id', $variantId)->where('store_id', $store->id)->first()
        ?? Listing::create([
            'seller_profile_id' => $seller->id, 'store_id' => $store->id, 'product_variant_id' => $variantId, 'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'mrp' => $price, 'selling_price' => $price, 'stock' => 10, 'status' => ListingStatus::Active,
        ]);

    $order = CustomerOrder::create([
        'order_number' => $number ?? 'SP-'.Str::upper(Str::random(8)),
        'user_id' => $customer->id,
        'store_id' => $store->id,
        'merchant_id' => $seller->id,
        'store_snapshot' => testStoreSnapshot($store),
        'status' => $status,
        'payment_method' => 'cod',
        'payment_status' => $status === 'delivered' ? 'paid' : 'pending',
        'grand_total' => $price,
        'item_count' => 1,
        'bill_snapshot' => ['lines' => [['code' => 'items', 'label' => 'Items total', 'amount' => $price]], 'grandTotal' => $price],
        'address_snapshot' => ['receiverName' => 'Asha', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'postalCode' => '560001'],
        'timeline' => [],
        'delivered_at' => $status === 'delivered' ? now()->subDay() : null,
    ]);
    $order->items()->create([
        'product_id' => $variant->product_id, 'product_variant_id' => $variantId, 'listing_id' => $listing->id, 'qty' => 1,
        'unit_price' => $price, 'unit_mrp' => $price, 'line_total' => $price, 'line_mrp' => $price,
        'product_snapshot' => ['id' => (string) $variant->product_id, 'name' => $variant->product->title], 'variant_snapshot' => ['id' => (string) $variantId, 'label' => '1 piece'],
    ]);

    return $order->load('items');
}

function testStore(int $merchantId): Store
{
    return Store::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->first()
        ?? Store::factory()->create(['merchant_id' => $merchantId]);
}

function testStoreSnapshot(Store $store): array
{
    return ['name' => $store->name, 'location' => ['lat' => (float) $store->lat, 'lng' => (float) $store->lng], 'address' => $store->only(['address_line1', 'address_line2', 'city', 'state', 'postal_code'])];
}

function testListing(array $fields): Listing
{
    $fields['store_id'] ??= testStore($fields['seller_profile_id'])->id;

    return Listing::create($fields);
}

/** A seller-app token for the account. */
function staffToken(User $user): string
{
    return app(CustomerApiTokenService::class)->issue($user, 'Staff phone', 'seller')['plain'];
}

function staffMember(Store $store, StoreStaffRole $role, ?string $phone = null): User
{
    $user = User::factory()->create(['phone' => $phone ?? '98'.fake()->unique()->numerify('########'), 'phone_verified_at' => now()]);
    $store->staff()->create(['user_id' => $user->id, 'role' => $role]);

    return $user;
}

/** The Livewire snapshot in a rendered page, to replay component calls through real update requests. */
function liveStoreSnapshot(string $html): string
{
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);

    return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function liveStoreAction(string $snapshot, string $method, array $updates = [], array $params = []): array
{
    return ['components' => [[
        'snapshot' => $snapshot,
        'updates' => (object) $updates,
        'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
    ]]];
}
