<?php

use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Exports\Enums\ExportStatus;
use App\Exports\Jobs\GenerateExport;
use App\Exports\Models\Export;
use App\Models\Admin;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerDocument;
use App\Models\SellerProfile;
use App\Models\Store;
use App\Models\StoreStaff;
use App\Models\User;
use App\Services\CustomerApiTokenService;
use App\Settlements\Enums\PayoutStatus;
use App\Settlements\Models\SellerFeeInvoice;
use App\Settlements\Models\SellerPayout;
use App\Settlements\Models\SellerPayoutBatch;
use App\Stores\Services\OpeningHours;
use App\Stores\Services\StoreProvisioning;
use App\Stores\Services\StoreSettings;
use App\Stores\Tenancy\MerchantScope;
use App\Support\AdminPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

function tenancyStoreForm(array $overrides = []): array
{
    return array_replace([
        'name' => 'Sector Market',
        'address_line1' => '12 Sector 10',
        'city' => 'Noida',
        'state' => 'Uttar Pradesh',
        'postal_code' => '201301',
        'lat' => 28.5355,
        'lng' => 77.3910,
        'delivery_radius_m' => 3000,
        'avg_prep_minutes' => 5,
        'delivery_mode' => 'platform_pool',
        'min_order_paise' => 0,
        'is_open' => false,
        'hours' => ['mon' => '06:00-01:00'],
    ], $overrides);
}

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

test('an approved merchant provisions a store and its owner with the current cart fee defaults', function () {
    $merchant = SellerProfile::factory()->approved()->create();
    $this->actingAs($merchant->user);
    $snapshot = liveStoreSnapshot($this->get(route('seller.stores.create'))->assertOk()->getContent());

    $form = tenancyStoreForm(['min_order_paise' => 5000, 'delivery_fee_paise' => 1, 'merchant_id' => 9999]);
    $this->postJson(Livewire::getUpdateUri(), liveStoreAction($snapshot, 'save', ['form' => $form]), ['X-Livewire' => 'true'])
        ->assertOk()->assertJsonPath('components.0.effects.redirect', route('seller.stores.index'));

    $store = Store::withoutGlobalScope(MerchantScope::class)->sole();
    expect($store->merchant_id)->toBe($merchant->id)
        ->and($store->is_open)->toBeFalse();
    $this->assertDatabaseHas('stores', ['id' => $store->id, 'min_order_paise' => 5000] + StoreSettings::feeDefaults());
    $this->assertDatabaseHas('store_staff', ['store_id' => $store->id, 'user_id' => $merchant->user_id, 'role' => 'owner']);
    expect(Store::query()->count())->toBe(0)
        ->and(StoreStaff::query()->count())->toBe(0);
});

test('a merchant cannot mount or replay store settings from a different merchant through Livewire', function () {
    $alice = SellerProfile::factory()->approved()->create();
    $bob = SellerProfile::factory()->approved()->create();
    $provisioning = app(StoreProvisioning::class);
    $a = $provisioning->create($alice, StoreSettings::ownerFields(tenancyStoreForm(['name' => 'Alice Market'])));
    $b = $provisioning->create($bob, StoreSettings::ownerFields(tenancyStoreForm(['name' => 'Bob Groceries'])));

    $this->actingAs($bob->user);
    $snapshot = liveStoreSnapshot($this->get(route('seller.stores.edit', $b))->assertOk()->getContent());

    $this->actingAs($alice->user)->get(route('seller.stores.index'))->assertOk()->assertSee($a->name)->assertDontSee($b->name);
    $this->get(route('seller.stores.edit', $b))->assertNotFound();
    $this->postJson(Livewire::getUpdateUri(), liveStoreAction($snapshot, 'archive'), ['X-Livewire' => 'true'])->assertNotFound();
    $this->assertDatabaseHas('stores', ['id' => $b->id, 'archived_at' => null]);

    $document = SellerDocument::factory()->create(['seller_profile_id' => $bob->id]);
    $this->get(route('seller.documents.show', $document))->assertNotFound();
});

test('a seller application snapshot cannot modify another merchant profile', function () {
    $applicant = SellerProfile::factory()->create(['status' => SellerStatus::Draft, 'store_name' => 'Original Business']);
    $snapshot = liveStoreSnapshot($this->actingAs($applicant->user)->get(route('seller.apply'))->assertOk()->getContent());
    $this->actingAs(User::factory()->create())->postJson(
        Livewire::getUpdateUri(),
        liveStoreAction($snapshot, 'saveStep1', ['store_name' => 'Altered Business']),
        ['X-Livewire' => 'true'],
    )->assertNotFound();

    $this->assertDatabaseHas('seller_profiles', ['id' => $applicant->id, 'store_name' => 'Original Business']);
});

test('selecting a different store invalidates an earlier inventory page snapshot', function () {
    $merchant = SellerProfile::factory()->approved()->create();
    $first = Store::factory()->create(['merchant_id' => $merchant->id]);
    $second = Store::factory()->create(['merchant_id' => $merchant->id]);
    $this->actingAs($merchant->user)->withSession(['seller_store_id' => $first->id]);
    $inventory = liveStoreSnapshot($this->get(route('seller.products.index'))->assertOk()->getContent());
    $storeList = liveStoreSnapshot($this->get(route('seller.stores.index'))->assertOk()->getContent());

    $this->postJson(Livewire::getUpdateUri(), liveStoreAction($storeList, 'selectStore', params: [$second->id]), ['X-Livewire' => 'true'])
        ->assertOk()->assertSessionHas('seller_store_id', $second->id);
    $this->postJson(Livewire::getUpdateUri(), liveStoreAction($inventory, '$refresh'), ['X-Livewire' => 'true'])->assertConflict();
});

test('seller web cannot read another merchant’s private catalogue or inject its draft into the wizard', function () {
    $alice = SellerProfile::factory()->approved()->create();
    $bob = SellerProfile::factory()->approved()->create();
    $pending = Product::factory()->qcPending()->create(['created_by' => $bob->id]);
    $draft = Product::factory()->create(['created_by' => $bob->id, 'qc_status' => ProductQcStatus::Draft]);

    $this->actingAs($alice->user)->get(route('seller.products.edit', $pending))->assertNotFound();
    $snapshot = liveStoreSnapshot($this->get(route('seller.products.create'))->assertOk()->getContent());
    $this->postJson(
        Livewire::getUpdateUri(),
        liveStoreAction($snapshot, 'loadDraft', params: [$draft->id]),
        ['X-Livewire' => 'true'],
    )->assertNotFound();

    $this->assertDatabaseHas('products', ['id' => $draft->id, 'created_by' => $bob->id, 'qc_status' => 'draft']);
});

test('seller tokens list their own stores and advance orders in the selected store only', function () {
    $alice = SellerProfile::factory()->approved()->create();
    $bob = SellerProfile::factory()->approved()->create();
    $provisioning = app(StoreProvisioning::class);
    $a = $provisioning->create($alice, StoreSettings::ownerFields(tenancyStoreForm(['name' => 'Alice Market'])));
    $second = $provisioning->create($alice, StoreSettings::ownerFields(tenancyStoreForm(['name' => 'Corner Market'])));
    $b = $provisioning->create($bob, StoreSettings::ownerFields(tenancyStoreForm(['name' => 'Bob Groceries'])));
    $buyer = User::factory()->create();
    $owned = appTestOrder($buyer, $alice, 'accepted', store: $a);
    $foreign = appTestOrder($buyer, $bob, 'accepted', store: $b);
    $otherStore = appTestOrder($buyer, $alice, 'accepted', store: $second);

    $token = app(CustomerApiTokenService::class)->issue($alice->user, 'Owner phone', 'seller')['plain'];
    $this->withToken($token)->withHeader('X-Store-Id', $b->id)->getJson('/api/v1/seller/stores')->assertOk()
        ->assertExactJson(['data' => [
            ['id' => $a->id, 'name' => $a->name, 'role' => 'owner', 'isOpen' => (bool) $a->is_open],
            ['id' => $second->id, 'name' => $second->name, 'role' => 'owner', 'isOpen' => (bool) $second->is_open],
        ]]);
    $this->getJson('/api/v1/seller/orders')->assertUnprocessable();
    $this->withHeader('X-Store-Id', $a->id);
    $this->getJson('/api/v1/seller/orders')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $owned->id);
    $this->postJson("/api/v1/seller/orders/{$foreign->id}/advance")->assertNotFound();
    $this->postJson("/api/v1/seller/orders/{$otherStore->id}/advance")->assertNotFound();
    $this->assertDatabaseHas('customer_orders', ['id' => $foreign->id, 'status' => 'accepted']);
    $this->assertDatabaseHas('customer_orders', ['id' => $otherStore->id, 'status' => 'accepted']);
    $this->postJson("/api/v1/seller/orders/{$owned->id}/advance")->assertOk()->assertJsonPath('data.status', 'picking');

    $foreignItem = $foreign->items()->firstOrFail();
    $foreignListing = $foreignItem->listing;
    $this->patchJson("/api/v1/seller/listings/{$foreignListing->id}", ['stock' => 999])->assertNotFound();
    $this->assertDatabaseHas('listings', ['id' => $foreignListing->id, 'stock' => $foreignListing->stock]);

    $bobProduct = Product::factory()->approved()->create(['created_by' => $bob->id]);
    $pendingVariant = ProductVariant::factory()->qcPending()->create(['product_id' => $bobProduct->id, 'barcode' => '1234567890123']);
    Listing::factory()->create(['seller_profile_id' => $bob->id, 'product_variant_id' => $pendingVariant->id]);
    $this->getJson('/api/v1/seller/products/barcode/1234567890123')->assertOk()
        ->assertJsonPath('data.catalogProduct', null)->assertJsonPath('data.listing', null);
});

test('admin store views span merchants and only the new permission can change fees', function () {
    $alice = SellerProfile::factory()->approved()->create();
    $bob = SellerProfile::factory()->approved()->create();
    $provisioning = app(StoreProvisioning::class);
    $store = $provisioning->create($alice, StoreSettings::ownerFields(tenancyStoreForm(['name' => 'Alice Market'])));
    $provisioning->create($bob, StoreSettings::ownerFields(tenancyStoreForm(['name' => 'Bob Groceries'])));
    $viewer = Admin::factory()->create();
    $viewer->givePermissionTo(Permission::findOrCreate(AdminPermissions::SELLERS_VIEW, 'admin'));
    $editor = Admin::factory()->create();
    $editor->givePermissionTo(Permission::findOrCreate(AdminPermissions::STORES_FEES_MANAGE, 'admin'));

    $route = route('admin.stores.fees', $store);
    $this->actingAs($viewer, 'admin')->get(route('admin.stores.index'))->assertOk()
        ->assertSee('Alice Market')->assertSee('Bob Groceries')->assertDontSee('Edit fees');
    $this->get($route)->assertForbidden();

    $snapshot = liveStoreSnapshot($this->actingAs($editor, 'admin')->get($route)->assertOk()->getContent());
    $action = liveStoreAction($snapshot, 'save', ['fees.delivery_fee_paise' => 3000, 'fees.free_delivery_from_paise' => '']);
    $this->actingAs($viewer, 'admin')->postJson(Livewire::getUpdateUri(), $action, ['X-Livewire' => 'true'])->assertForbidden();
    $this->assertDatabaseHas('stores', ['id' => $store->id, 'delivery_fee_paise' => 2500]);

    $this->actingAs($editor, 'admin')->postJson(Livewire::getUpdateUri(), $action, ['X-Livewire' => 'true'])->assertOk();
    $this->assertDatabaseHas('stores', ['id' => $store->id, 'delivery_fee_paise' => 3000, 'free_delivery_from_paise' => null]);
    $this->assertDatabaseHas('admin_activity_logs', ['action' => 'store.fees.updated', 'subject_id' => $store->id, 'admin_id' => $editor->id]);
});

test('store hours use India time across midnight and week boundaries and respect merchant status and overrides', function () {
    $merchant = SellerProfile::factory()->approved()->create();
    $store = app(StoreProvisioning::class)->create($merchant, StoreSettings::ownerFields(tenancyStoreForm([
        'hours' => ['sun' => '09:00-13:00, 22:00-01:00', 'mon' => '01:00-02:00, 07:00-10:00'],
        'is_open' => true,
    ])));
    $at = fn (string $time) => CarbonImmutable::parse($time, 'UTC');

    expect($store->isOpenAt($at('2026-12-06 16:29')))->toBeFalse()
        ->and($store->isOpenAt($at('2026-12-06 16:30')))->toBeTrue()
        ->and($store->isOpenAt($at('2026-12-06 19:00')))->toBeTrue()
        ->and($store->isOpenAt($at('2026-12-06 19:30')))->toBeTrue()
        ->and($store->isOpenAt($at('2026-12-06 20:30')))->toBeFalse();
    $store->is_open = false;
    expect($store->isOpenAt($at('2026-12-06 19:00')))->toBeFalse();
    $store->is_open = true;
    $merchant->status = SellerStatus::Suspended;
    $store->setRelation('merchant', $merchant);
    expect($store->isOpenAt($at('2026-12-06 19:00')))->toBeFalse();
    $merchant->status = SellerStatus::Approved;
    $store->archived_at = now();
    expect($store->isOpenAt($at('2026-12-06 19:00')))->toBeFalse();
});

test('overlapping, invalid and zero-length opening intervals are rejected', function (array $schedule) {
    expect(fn () => OpeningHours::fromForm($schedule))->toThrow(ValidationException::class);
})->with([
    'overnight overlap' => [['mon' => '22:00-02:00', 'tue' => '01:00-03:00']],
    'week wrap overlap' => [['sun' => '22:00-02:00', 'mon' => '01:00-03:00']],
    'two overlapping windows' => [['mon' => '10:00-12:00, 11:00-14:00']],
    'zero length' => [['sun' => '10:00-10:00']],
    'malformed time' => [['sun' => '24:00-01:00']],
]);

test('unapproved merchants cannot provision and a store cannot have duplicate staff membership', function () {
    $merchant = SellerProfile::factory()->create(['status' => SellerStatus::Pending]);
    $this->actingAs($merchant->user)->get(route('seller.stores.create'))->assertRedirect(route('seller.apply'));
    $merchant->update(['status' => SellerStatus::Approved]);
    $store = app(StoreProvisioning::class)->create($merchant, StoreSettings::ownerFields(tenancyStoreForm()));

    expect(fn () => $store->staff()->create(['user_id' => $merchant->user_id, 'role' => 'picker']))->toThrow(QueryException::class);
});

test('a queued merchant export fails if the requester loses access before execution', function () {
    $merchant = SellerProfile::factory()->approved()->create();
    $export = Export::create([
        'seller_profile_id' => $merchant->id,
        'requested_by_type' => Export::REQUESTED_BY_USER,
        'requested_by_id' => $merchant->user_id,
        'report' => 'settlements',
        'filters' => ['from' => '2026-11-01', 'to' => '2026-11-30'],
        'status' => ExportStatus::Queued,
    ]);
    $merchant->user->forceFill(['is_active' => false])->save();

    app()->call([new GenerateExport($export->id), 'handle']);

    expect($export->fresh()->status)->toBe(ExportStatus::Failed)
        ->and($export->fresh()->file_path)->toBeNull();
});

test('a merchant sees only its own payouts and cannot open another merchant\'s fee invoice', function () {
    $alice = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    $bob = SellerProfile::factory()->create(['status' => SellerStatus::Approved]);
    foreach ([[$alice, 'BATCH-ALICE'], [$bob, 'BATCH-BOBBY']] as [$merchant, $number]) {
        $batch = SellerPayoutBatch::create(['batch_number' => $number, 'cutoff_date' => now()->toDateString(), 'status' => 'completed', 'total_sellers_count' => 1, 'total_amount' => 150000]);
        SellerPayout::create([
            'payout_batch_id' => $batch->id, 'seller_profile_id' => $merchant->id, 'gross_settlement_amount' => 150000, 'carried_balance_deduction' => 0,
            'net_amount' => 150000, 'status' => PayoutStatus::Paid, 'utr' => 'UTR'.$number,
            'bank_account_holder' => 'A', 'bank_account_number_masked' => 'XXXX1234', 'bank_ifsc' => 'HDFC0001234', 'bank_fingerprint' => 'fp-'.$number,
        ]);
    }
    $bobInvoice = SellerFeeInvoice::create([
        'invoice_number' => 'FI2627-00001', 'financial_year' => '2627', 'period' => now()->format('Y-m'), 'invoice_date' => now()->toDateString(),
        'seller_profile_id' => $bob->id, 'supplier' => ['legal_name' => 'ORIGINITEMS', 'gstin' => '06DBDPK9901F1ZR', 'address' => 'Faridabad', 'state' => 'Haryana'], 'recipient' => ['legal_name' => 'Bob Stores', 'gstin' => null, 'address' => 'Noida'], 'place_of_supply' => 'Haryana', 'is_inter_state' => false,
        'lines' => [], 'taxable_paise' => 1000, 'gst_paise' => 180, 'total_paise' => 1180, 'ledger_gst_paise' => 180,
    ]);

    Livewire::actingAs($alice->user)->test('pages::seller.payments-index')->call('setTab', 'payouts')
        ->assertSee('BATCH-ALICE')->assertDontSee('BATCH-BOBBY');
    $this->actingAs($alice->user)->get(route('seller.fee-invoices.show', $bobInvoice->id))->assertNotFound();
    $this->actingAs($bob->user)->get(route('seller.fee-invoices.show', $bobInvoice->id))->assertOk();
});
