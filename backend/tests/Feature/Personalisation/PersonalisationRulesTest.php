<?php

use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Models\Admin;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Personalisation\PersonalisationRules;
use App\Personalisation\PersonalisationService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(fn () => Storage::fake('local'));

function rulesSeller(): User
{
    $user = User::factory()->create();
    SellerProfile::factory()->create(['user_id' => $user->id, 'status' => SellerStatus::Approved]);

    return $user;
}

/**
 * @param  array<int, array<string, mixed>>  $fields
 * @return array<string, string>
 */
function ruleErrors(array $fields): array
{
    try {
        app(PersonalisationRules::class)->clean($fields);
    } catch (ValidationException $e) {
        return collect($e->errors())->map(fn ($messages) => $messages[0])->all();
    }

    return [];
}

test('sellers may ask for names, a message, a date and one photo, with keys made from the labels', function () {
    $clean = app(PersonalisationRules::class)->clean([
        ['label' => 'Names', 'type' => 'text', 'required' => true, 'max' => 40],
        ['label' => "Child's name", 'type' => 'text', 'max' => 60],
        ['label' => 'Names', 'type' => 'text'],
        ['label' => 'Birthday', 'type' => 'date', 'help' => 'We print it under the name'],
        ['label' => 'Your photo', 'type' => 'photo', 'required' => '1'],
    ]);

    expect(collect($clean)->pluck('key')->all())->toBe(['names', 'childs_name', 'names_2', 'birthday', 'your_photo'])
        ->and($clean[0]['required'])->toBeTrue()
        ->and($clean[4]['required'])->toBeTrue()
        ->and($clean[3])->not->toHaveKey('max')
        ->and($clean[3]['help'])->toBe('We print it under the name');
});

test('fields that ask for identity, bank, codes or contact details are refused', function (string $label, string $kind) {
    expect(ruleErrors([['label' => $label, 'type' => 'text']])['personalisationFields.0.label'] ?? null)
        ->toContain($kind);
})->with([
    ['Aadhaar number', 'identity documents'],
    ['PAN card', 'identity documents'],
    ['UPI ID for refund', 'bank and payment details'],
    ['Card number', 'bank and payment details'],
    ['OTP', 'passwords and codes'],
    ['Your PIN', 'passwords and codes'],
    ['WhatsApp number', 'contact details'],
    ['Delivery address', 'contact details'],
    ['Email', 'contact details'],
]);

test('hints and examples are checked too, and harmless words that contain blocked ones pass', function () {
    expect(ruleErrors([['label' => 'Names', 'type' => 'text', 'help' => 'Also send your mobile number']]))->toHaveKey('personalisationFields.0.help')
        ->and(ruleErrors([['label' => 'Names', 'type' => 'text', 'placeholder' => 'name@email.com']]))->toHaveKey('personalisationFields.0.placeholder')
        ->and(ruleErrors([['label' => 'Spinner colour', 'type' => 'text'], ['label' => 'Pinky promise message', 'type' => 'text']]))->toBe([]);
});

test('at most five fields and one photo, with short labels and a sane text length', function () {
    $six = array_fill(0, 6, ['label' => 'Name', 'type' => 'text']);

    expect(ruleErrors($six))->toHaveKey('personalisationFields')
        ->and(ruleErrors([['label' => 'Photo 1', 'type' => 'photo'], ['label' => 'Photo 2', 'type' => 'photo']]))->toHaveKey('personalisationFields.1.type')
        ->and(ruleErrors([['label' => 'A', 'type' => 'text']]))->toHaveKey('personalisationFields.0.label')
        ->and(ruleErrors([['label' => 'Names', 'type' => 'text', 'max' => 500]]))->toHaveKey('personalisationFields.0.max')
        ->and(ruleErrors([['label' => 'Names', 'type' => 'file']]))->toHaveKey('personalisationFields.0.type');
});

test('customers cannot type phone numbers, email, ID, bank or card details into the details', function () {
    $product = makeSearchableProduct(['title' => 'Name Lamp']);
    $product->forceFill(['personalisation' => ['fields' => [['key' => 'names', 'label' => 'Names', 'type' => 'text', 'required' => true, 'max' => 60]]]])->save();
    $service = app(PersonalisationService::class);

    foreach (['Rahul 98765 43210', '+91 9876543210', 'rahul@gmail.com', 'rahul@okaxis', '1234 5678 9012', 'ABCDE1234F', '4111 1111 1111 1111', 'SBIN0001234'] as $answer) {
        expect(fn () => $service->capture($product, ['names' => $answer]))->toThrow(ValidationException::class, 'Please do not enter phone numbers');
    }

    foreach (['Rahul & Priya', 'Happy 25th Anniversary', 'Aarav 14.02.2024', 'Batch of 2010', 'Order 1234567890123'] as $answer) {
        expect($service->capture($product, ['names' => $answer])['fields'][0]['value'])->toBe($answer);
    }
});

test('the product page warns customers to write only what goes on the product', function () {
    $product = makeSearchableProduct(['title' => 'Name Lamp']);
    $product->forceFill(['personalisation' => ['fields' => [['key' => 'names', 'label' => 'Names', 'type' => 'text', 'required' => true]]]])->save();
    $product = $product->fresh(['variants']);

    Livewire::test('pages::storefront.product-show', ['slug' => $product->slug, 'upid' => $product->variants->first()->upid])
        ->assertSee('Write only what goes on the product')
        ->set('personalisationValues.names', 'Call me on 9876543210')
        ->call('addToCart')
        ->assertHasErrors('personalisation.names');
});

test('a seller sets up the details in the add-product wizard, and blocked fields stop step 3', function () {
    $user = rulesSeller();
    $product = Product::factory()->create();

    $wizard = Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->call('startNewProduct')
        ->set('vertical_id', $product->vertical_id)
        ->set('brand_id', $product->brand_id)
        ->set('title', 'Name Night Lamp')
        ->set('description', 'Acrylic night lamp engraved with your names.')
        ->set('generic_name', 'Night lamp')
        ->set('net_quantity', '1')
        ->set('currentStep', 3)
        ->set('madeToOrder', true)
        ->assertSet('personalisationFields.0.label', 'Names')
        ->assertSee('Never ask for')
        ->call('addPersonalisationField', 'photo')
        ->call('addPersonalisationField', 'photo')
        ->assertCount('personalisationFields', 2)
        ->call('addPersonalisationField', 'text')
        ->set('personalisationFields.2.label', 'Mobile number')
        ->set('uploadedImages', [wizardPhoto()])->call('savePhotos')->call('saveDetails')
        ->assertHasErrors('personalisationFields.2.label')
        ->assertSee('Customers cannot be asked for contact details')
        ->assertSet('currentStep', 3);

    $wizard->call('removePersonalisationField', 2)
        ->set('uploadedImages', [wizardPhoto()])->call('savePhotos')->call('saveDetails')
        ->assertHasNoErrors()
        ->assertSet('currentStep', 4);

    $draft = Product::where('qc_status', ProductQcStatus::Draft)->latest('id')->firstOrFail();
    expect(collect($draft->personalisation['fields'])->pluck('type', 'key')->all())->toBe(['names' => 'text', 'your_photo' => 'photo']);

    // Back to the draft later: the fields are there
    Livewire::actingAs($user)
        ->test('pages::seller.products-create')
        ->assertSet('madeToOrder', true)
        ->assertSet('personalisationFields.1.type', 'photo');
});

test('an edit to an approved product waits for QC, and the reviewer sees what customers will be asked', function () {
    $user = rulesSeller();
    $product = Product::factory()->approved()->create(['created_by' => $user->sellerProfile->id]);
    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'variant_attributes' => []]);
    Listing::factory()->create(['product_variant_id' => $variant->id, 'seller_profile_id' => $user->sellerProfile->id]);

    Livewire::actingAs($user)
        ->test('pages::seller.products-edit', ['product' => $product])
        ->set('madeToOrder', true)
        ->set('personalisationFields.0.label', 'Baby name')
        ->call('saveCatalogContent')
        ->assertHasNoErrors();

    $product->refresh();
    expect($product->personalisation)->toBeNull()
        ->and($product->pending_changes['personalisation']['fields'][0]['key'])->toBe('baby_name');

    $admin = Admin::factory()->superAdmin()->create();
    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.catalog.products')
        ->call('openReviewModal', $product->id)
        ->assertSee('Pending: customers will be asked')
        ->assertSee('Baby name');

    $product->approve($admin);
    expect($product->fresh()->personalisation['fields'][0]['label'])->toBe('Baby name');
});

test('a product whose fields break the rules cannot be approved', function () {
    $admin = Admin::factory()->superAdmin()->create();
    $product = Product::factory()->qcPending()->create(['personalisation' => ['fields' => [['key' => 'aadhaar', 'label' => 'Aadhaar number', 'type' => 'text']]]]);
    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'variant_attributes' => []]);
    Listing::factory()->create(['product_variant_id' => $variant->id]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.catalog.products')
        ->call('openReviewModal', $product->id)
        ->assertSee('Asks for identity documents: not allowed')
        ->assertSee('Approve Blocked')
        ->call('approveProduct', $product->id)
        ->assertSee('ask customers for something not allowed');

    expect(fn () => $product->approve($admin))->toThrow(DomainException::class)
        ->and($product->fresh()->qc_status)->toBe(ProductQcStatus::QcPending);
});
