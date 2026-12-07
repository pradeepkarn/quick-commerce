<?php

use App\Catalog\Models\PackRead;
use App\Catalog\PhotoRead\PackFields;
use App\Catalog\PhotoRead\PackReadService;
use App\Catalog\Support\EditsDeclaration;
use App\Models\Listing;
use App\Models\ProductImage;
use App\Models\SellerProfile;
use App\Stores\Enums\StoreStaffRole;
use App\Stores\Tenancy\MerchantScope;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

// Ready catalogue T6, Snap to add (docs/prompts/catalogue-templates.md in the WaahShop root): the seller photographs a
// pack, Gemini reads it, the create form opens filled in. Gemini is faked here: no real call, no cost.

const GEMINI_URL = 'generativelanguage.googleapis.com/*';

/** A Gemini generateContent answer holding these fields (value, sure) as its JSON text. */
function geminiAnswer(array $fields, int $in = 6000, int $out = 400, int $thoughts = 600): array
{
    $all = [];
    foreach (array_keys(PackFields::FIELDS) as $name) {
        $all[$name] = $fields[$name] ?? ['value' => null, 'sure' => false];
    }

    return [
        'candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => json_encode($all)]]], 'finishReason' => 'STOP']],
        'usageMetadata' => ['promptTokenCount' => $in, 'candidatesTokenCount' => $out, 'thoughtsTokenCount' => $thoughts, 'totalTokenCount' => $in + $out + $thoughts],
    ];
}

function packPhoto(string $name = 'front.jpg'): UploadedFile
{
    return UploadedFile::fake()->image($name, 800, 600);
}

beforeEach(function () {
    Storage::fake('public');
    config([
        'photo_read.enabled' => true,
        'photo_read.provider' => 'gemini',
        'photo_read.model' => null,
        'photo_read.providers.gemini.key' => 'test-key',
        'photo_read.daily_limit_per_seller' => 50,
        'photo_read.daily_limit_site' => 1000,
    ]);

    $this->merchant = SellerProfile::factory()->approved()->create();
    $this->store = testStore($this->merchant->id);
    $this->owner = staffToken($this->merchant->user);
    $this->vertical = makeSearchableProduct(['title' => 'Masala Munch 75 g', 'brand' => 'Kurkure', 'category' => 'Snacks', 'vertical' => 'Chips'])->vertical;
});

test('the photos go to Gemini and the cleaned fields come back with how sure it was', function () {
    Http::fake([GEMINI_URL => Http::response(geminiAnswer([
        'brand' => ['value' => "Lay's", 'sure' => true],
        'name' => ['value' => "Lay's Classic Salted Potato Chips", 'sure' => true],
        'netQuantity' => ['value' => '52', 'sure' => true],
        'netQuantityUnit' => ['value' => 'gm', 'sure' => true],
        'mrp' => ['value' => '₹20.00', 'sure' => false],
        'foodMark' => ['value' => 'veg', 'sure' => true],
        'fssaiLicence' => ['value' => '1001 2345 6789 01', 'sure' => true],
        'countryOfOrigin' => ['value' => 'India', 'sure' => true],
        'barcode' => ['value' => '8901491101837', 'sure' => true],
        'productTypeId' => ['value' => (string) $this->vertical->id, 'sure' => true],
    ]))]);

    $res = $this->withToken($this->owner)
        ->post('/api/v1/seller/products/read-photos', ['photos' => [packPhoto(), packPhoto('back.jpg')]], ['Accept' => 'application/json'])
        ->assertCreated();

    expect($res->json('data.fields.brand'))->toBe(['value' => "Lay's", 'sure' => true])
        ->and($res->json('data.fields.netQuantity.value'))->toEqual(52)
        ->and($res->json('data.fields.netQuantityUnit.value'))->toBe('g')
        ->and($res->json('data.fields.mrp'))->toBe(['value' => 2000, 'sure' => false])
        ->and($res->json('data.fields.fssaiLicence.value'))->toBe('10012345678901')
        ->and($res->json('data.fields.countryOfOrigin.value'))->toBe('IN')
        ->and($res->json('data.fields.productTypeId.value'))->toBe((string) $this->vertical->id)
        ->and($res->json('data.fields.ingredients'))->toBe(['value' => null, 'sure' => false])
        ->and($res->json('data.photos'))->toHaveCount(2);

    // Key in the header (never in the URL), both photos inline, JSON schema output, our product types in the prompt
    Http::assertSent(function (HttpRequest $request) {
        $body = $request->data();

        return str_contains($request->url(), 'models/gemini-3.8-flash:generateContent')
            && ! str_contains($request->url(), 'test-key')
            && $request->header('x-goog-api-key') === ['test-key']
            && count(array_filter($body['contents'][0]['parts'], fn ($p) => isset($p['inlineData']))) === 2
            && $body['generationConfig']['responseMimeType'] === 'application/json'
            && isset($body['generationConfig']['responseJsonSchema']['properties']['fssaiLicence'])
            && str_contains($body['systemInstruction']['parts'][0]['text'], $this->vertical->id.': '.$this->vertical->name);
    });

    // Logged with tokens (thinking billed as output) and cost: 6000 × 0.75 + 1000 × 3.75 = 8250 millionths of a dollar
    $log = PackRead::query()->sole();
    expect($log->seller_profile_id)->toBe($this->merchant->id)
        ->and($log->status)->toBe('read')
        ->and($log->model)->toBe('gemini-3.8-flash')
        ->and($log->input_tokens)->toBe(6000)
        ->and($log->output_tokens)->toBe(1000)
        ->and($log->cost_micro_usd)->toBe(8250);
    Storage::disk('public')->assertExists($log->photo_paths);
});

test('values that do not look right are dropped, never passed on', function () {
    $clean = PackFields::clean([
        'fssaiLicence' => ['value' => '1234567890123', 'sure' => true],      // 13 digits
        'barcode' => ['value' => '12AB', 'sure' => true],
        'netQuantity' => ['value' => '500', 'sure' => true],
        'netQuantityUnit' => ['value' => 'bottle', 'sure' => true],          // not a unit we sell in
        'productTypeId' => ['value' => '999999', 'sure' => true],            // not on our list
        'countryOfOrigin' => ['value' => 'XX', 'sure' => true],
        'foodMark' => ['value' => 'Non-Veg', 'sure' => true],
        'mrp' => ['value' => 'null', 'sure' => true],
        'brand' => ['value' => '   ', 'sure' => true],
    ], ['1', '2']);

    foreach (['fssaiLicence', 'barcode', 'netQuantity', 'netQuantityUnit', 'productTypeId', 'countryOfOrigin', 'mrp', 'brand', 'name'] as $field) {
        expect($clean[$field])->toBe(['value' => null, 'sure' => false]);
    }
    expect($clean['foodMark'])->toBe(['value' => 'non_veg', 'sure' => true]);
});

test('a failed or blocked read tells the seller to fill the form, and is still logged', function () {
    Http::fake([GEMINI_URL => Http::sequence()
        ->push(['promptFeedback' => ['blockReason' => 'SAFETY'], 'usageMetadata' => ['promptTokenCount' => 5000]])
        ->push(['error' => ['message' => 'quota']], 429)
        ->push(['candidates' => [['content' => ['parts' => [['text' => 'not json']]], 'finishReason' => 'STOP']]]),
    ]);
    $send = fn () => $this->withToken($this->owner)->post('/api/v1/seller/products/read-photos', ['photos' => [packPhoto()]], ['Accept' => 'application/json']);

    $send()->assertUnprocessable()->assertJsonPath('error.code', 'photo_read_failed')
        ->assertJsonPath('error.message', 'These photos could not be read. Take clear photos of the pack only.');
    $send()->assertUnprocessable()->assertJsonPath('error.message', 'The photo reader is busy. Try again in a minute.');
    $send()->assertUnprocessable()->assertJsonPath('error.code', 'photo_read_failed');

    $logs = PackRead::query()->orderBy('id')->get();
    expect($logs->pluck('status')->unique()->all())->toBe(['failed'])
        ->and($logs[0]->error)->toBe('blocked: SAFETY')
        ->and($logs[0]->input_tokens)->toBe(5000)
        ->and($logs[1]->error)->toBe('HTTP 429: quota');
});

test('off, or without a key, the app is told to hide Snap to add and reads are refused', function () {
    Http::fake();
    $this->withToken($this->owner)->getJson('/api/v1/seller/products/read-photos')->assertOk()
        ->assertJsonPath('data.enabled', true)->assertJsonPath('data.remainingToday', 50)->assertJsonPath('data.maxPhotos', 4);

    config(['photo_read.providers.gemini.key' => '']);
    $this->getJson('/api/v1/seller/products/read-photos')->assertOk()->assertJsonPath('data.enabled', false);
    $this->post('/api/v1/seller/products/read-photos', ['photos' => [packPhoto()]], ['Accept' => 'application/json'])
        ->assertStatus(503)->assertJsonPath('error.code', 'photo_read_off');

    config(['photo_read.providers.gemini.key' => 'test-key', 'photo_read.enabled' => false]);
    $this->getJson('/api/v1/seller/products/read-photos')->assertJsonPath('data.enabled', false);
    Http::assertNothingSent();
});

test('the daily limits per seller and for the whole site stop reads', function () {
    Http::fake([GEMINI_URL => Http::response(geminiAnswer([]))]);
    config(['photo_read.daily_limit_per_seller' => 2]);
    $send = fn () => $this->withToken($this->owner)->post('/api/v1/seller/products/read-photos', ['photos' => [packPhoto()]], ['Accept' => 'application/json']);

    $send()->assertCreated();
    $send()->assertCreated();
    $send()->assertStatus(429)->assertJsonPath('error.code', 'photo_read_limit');
    $this->getJson('/api/v1/seller/products/read-photos')->assertJsonPath('data.remainingToday', 0);

    // Yesterday's reads do not count; the site limit counts every seller's reads
    PackRead::query()->update(['created_at' => now()->subDay()]);
    config(['photo_read.daily_limit_per_seller' => 50, 'photo_read.daily_limit_site' => 1]);
    PackRead::query()->create(['source' => 'admin_test', 'provider' => 'gemini', 'model' => 'gemini-3.8-flash', 'status' => 'read']);
    $send()->assertStatus(429);
    Http::assertSentCount(2);
});

test('photos are checked: 1 to 4 images only', function () {
    Http::fake();
    $send = fn (array $photos) => $this->withToken($this->owner)->post('/api/v1/seller/products/read-photos', ['photos' => $photos], ['Accept' => 'application/json']);

    $send([])->assertUnprocessable()->assertJsonPath('error.fields.photos.0', 'Add at least one photo of the pack.');
    $send(array_fill(0, 5, packPhoto()))->assertUnprocessable()->assertJsonPath('error.fields.photos.0', 'Up to 4 photos.');
    $send([UploadedFile::fake()->create('label.pdf', 10, 'application/pdf')])->assertUnprocessable()
        ->assertJsonPath('error.fields', fn ($f) => str_contains(json_encode($f), 'JPG, PNG or WebP'));
    Http::assertNothingSent();
});

test('a product made from the read takes its photos, once, and its declaration starts from the pack', function () {
    Http::fake([GEMINI_URL => Http::response(geminiAnswer([
        'manufacturerName' => ['value' => 'Pepsico India Holdings Pvt Ltd', 'sure' => true],
        'manufacturerAddress' => ['value' => 'Plot 1, Sector 5, Gurugram, Haryana 122001', 'sure' => false],
        'countryOfOrigin' => ['value' => 'IN', 'sure' => true],
        'fssaiLicence' => ['value' => '10012345678901', 'sure' => true],
    ]))]);
    $readId = $this->withToken($this->owner)
        ->post('/api/v1/seller/products/read-photos', ['photos' => [packPhoto(), packPhoto('back.jpg')]], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.readId');

    $body = ['verticalId' => $this->vertical->id, 'title' => 'Classic Salted Chips', 'brandName' => "Lay's",
        'netQuantity' => 52, 'netQuantityUnit' => 'g', 'mrp' => 2000, 'price' => 2000, 'stock' => 10, 'photoReadId' => $readId];
    $listingId = $this->postJson('/api/v1/seller/products', $body)->assertCreated()->json('data.listingId');

    $product = Listing::withoutGlobalScope(MerchantScope::class)->findOrFail($listingId)->variant->product;
    $images = ProductImage::query()->where('product_id', $product->id)->orderBy('sort_order')->get();
    expect($images)->toHaveCount(2)
        ->and($images[0]->is_primary)->toBeTrue()
        ->and($images->pluck('path')->every(fn ($p) => str_starts_with($p, 'products/snap/')))->toBeTrue()
        ->and(PackRead::query()->sole()->product_id)->toBe($product->id);
    Storage::disk('public')->assertExists($images->pluck('path')->all());

    // The same photos cannot make a second product
    $this->postJson('/api/v1/seller/products', ['title' => 'Again'] + $body)->assertUnprocessable()
        ->assertJsonPath('error.fields.photoReadId.0', 'Those photos are no longer available.');

    // The declaration form starts from what the pack says; the seller still confirms
    $form = new class
    {
        use EditsDeclaration;

        public SellerProfile $seller;

        public function load($product): void
        {
            $this->fillDeclaration($product);
        }

        private function declaringSeller(): SellerProfile
        {
            return $this->seller;
        }
    };
    $form->seller = $this->merchant;
    $form->load($product);
    expect($form->declaration['manufacturer_name'])->toBe('Pepsico India Holdings Pvt Ltd')
        ->and($form->declaration['country_of_origin'])->toBe('IN')
        ->and($form->declaration['fssai_licence'])->toBe('10012345678901')
        ->and($form->declaration['confirmed'])->toBeFalse();
});

test('another seller cannot use my read, and unused photos are deleted after a week', function () {
    Http::fake([GEMINI_URL => Http::response(geminiAnswer([]))]);
    $readId = $this->withToken($this->owner)->post('/api/v1/seller/products/read-photos', ['photos' => [packPhoto()]], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.readId');

    $other = SellerProfile::factory()->approved()->create();
    testStore($other->id);
    $this->withToken(staffToken($other->user))->postJson('/api/v1/seller/products', [
        'verticalId' => $this->vertical->id, 'title' => 'Borrowed', 'netQuantity' => 1, 'netQuantityUnit' => 'pack',
        'mrp' => 1000, 'price' => 1000, 'stock' => 1, 'photoReadId' => $readId,
    ])->assertUnprocessable()->assertJsonPath('error.fields.photoReadId.0', 'Those photos are no longer available.');

    $read = PackRead::query()->sole();
    $paths = $read->photo_paths;
    $read->forceFill(['created_at' => now()->subDays(8)])->save();
    expect(app(PackReadService::class)->pruneUnused())->toBe(1)
        ->and($read->fresh()->photo_paths)->toBeNull();
    Storage::disk('public')->assertMissing($paths);
});

test('a picker cannot read photos', function () {
    Http::fake();
    $picker = staffMember($this->store, StoreStaffRole::Picker);
    $this->withToken(staffToken($picker))->post('/api/v1/seller/products/read-photos', ['photos' => [packPhoto()]], ['Accept' => 'application/json'])
        ->assertForbidden();
    Http::assertNothingSent();
});
