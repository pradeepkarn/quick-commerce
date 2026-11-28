<?php

use App\Checkout\Models\CheckoutIntent;
use App\Checkout\Services\CheckoutIntentService;
use App\Models\CartItem;
use App\Models\CustomerAddress;
use App\Models\Product;
use App\Models\User;
use App\Orders\DTOs\PlaceOrderData;
use App\Orders\Models\OrderItem;
use App\Orders\Services\OrderService;
use App\Personalisation\PersonalisationService;
use App\Services\CartService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(fn () => Storage::fake('local'));

/**
 * A buyable couple-photo lamp that asks for names, an optional date and a photo.
 */
function personalisedProduct(): Product
{
    $product = makeSearchableProduct(['title' => 'Couple Photo Lamp']);
    $product->forceFill(['personalisation' => ['fields' => [
        ['key' => 'names', 'label' => 'Names', 'type' => 'text', 'required' => true, 'max' => 40],
        ['key' => 'date', 'label' => 'Date', 'type' => 'date', 'required' => false],
        ['key' => 'photo', 'label' => 'Your photo', 'type' => 'photo', 'required' => true],
    ]]])->save();

    return $product->fresh(['variants.listings']);
}

function lampPage(Product $product)
{
    return Livewire::test('pages::storefront.product-show', ['slug' => $product->slug, 'upid' => $product->variants->first()->upid]);
}

function photoUpload(): UploadedFile
{
    return UploadedFile::fake()->image('us.jpg', 400, 400);
}

test('the details are checked: required fields, length, a real date and a real photo', function () {
    $product = personalisedProduct();
    $service = app(PersonalisationService::class);

    expect(fn () => $service->capture($product, ['names' => ''], []))->toThrow(ValidationException::class);

    try {
        $service->capture($product, ['names' => str_repeat('a', 41), 'date' => '2024-02-31'], ['photo' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')]);
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toEqualCanonicalizing(['personalisation.names', 'personalisation.date', 'personalisation.photo']);
    }

    $details = $service->capture($product, ['names' => '<b>Rahul</b>  & Priya', 'date' => '2024-02-14'], ['photo' => photoUpload()]);
    $byKey = collect($details['fields'])->keyBy('key');

    expect($byKey['names']['value'])->toBe('Rahul & Priya')
        ->and($byKey['date']['value'])->toBe('2024-02-14')
        ->and($service->photoExists($byKey['photo']['value']))->toBeTrue()
        ->and($byKey['photo']['value'])->toStartWith('personalisation/');
});

test('the product page will not add a made-to-order item without its details', function () {
    $product = personalisedProduct();

    lampPage($product)
        ->assertSee('Personalise it')
        ->call('addToCart')
        ->assertHasErrors(['personalisation.names', 'personalisation.photo']);

    expect(CartItem::count())->toBe(0);
});

test('the details go on the cart line, and adding again updates them instead of the quantity', function () {
    $product = personalisedProduct();

    lampPage($product)
        ->set('personalisationValues.names', 'Rahul & Priya')
        ->set('personalisationPhoto', photoUpload())
        ->call('addToCart')
        ->assertHasNoErrors();

    $line = CartItem::sole();
    expect(collect($line->personalisation['fields'])->pluck('value', 'key')['names'])->toBe('Rahul & Priya');

    // Back on the page: the names are filled in, and the saved photo is kept
    lampPage($product)
        ->assertSet('personalisationValues.names', 'Rahul & Priya')
        ->assertSee('UPDATE DETAILS IN CART')
        ->set('personalisationValues.names', 'Rahul & Priya Sharma')
        ->call('addToCart')
        ->assertHasNoErrors();

    $line->refresh();
    $fields = collect($line->personalisation['fields'])->keyBy('key');
    expect($line->qty)->toBe(1)
        ->and($fields['names']['value'])->toBe('Rahul & Priya Sharma')
        ->and($fields)->toHaveKey('photo');
});

test('checkout from the cart stops while a made-to-order line has no details', function () {
    $product = personalisedProduct();
    $listing = $product->variants->first()->listings->first();
    $user = User::factory()->create();

    // A line from before the product became made to order
    $this->actingAs($user);
    $product->forceFill(['personalisation' => null])->save();
    app(CartService::class)->add($listing->id);
    $product->forceFill(['personalisation' => personalisedProduct()->personalisation])->save();

    $view = app(CartService::class)->view(true);
    expect($view['sellers'][0]['items'][0]['personalisation_missing'])->toBeTrue()
        ->and($view['sellers'][0]['items'][0]['personalisation_url'])->toContain('/p/');

    Livewire::test('pages::storefront.cart')
        ->call('placeOrder')
        ->assertNoRedirect()
        ->assertSee('Add your personalisation details');
});

test('an order keeps the details on its item, and refuses a made-to-order line without them', function () {
    $product = personalisedProduct();
    $listing = $product->variants->first()->listings->first();
    $user = User::factory()->create();
    $address = CustomerAddress::create([
        'user_id' => $user->id, 'name' => 'Asha', 'phone' => '9876543210', 'pincode' => '400001', 'locality' => 'Colaba',
        'address_line' => '1 Fort St', 'city' => 'Mumbai', 'state' => 'Maharashtra', 'type' => 'home', 'is_default' => true,
    ]);
    $details = app(PersonalisationService::class)->capture($product, ['names' => 'Rahul & Priya'], ['photo' => photoUpload()]);

    $order = fn (?array $personalisation) => app(OrderService::class)->place(new PlaceOrderData(
        userId: $user->id,
        addressId: $address->id,
        paymentMethod: 'cash_on_delivery',
        lines: [['listing_id' => $listing->id, 'qty' => 1, 'personalisation' => $personalisation]],
        expectedTotal: (int) $listing->selling_price,
        idempotencyKey: (string) Str::ulid(),
    ));

    expect(fn () => $order(null))->toThrow(DomainException::class, 'Add your personalisation details');

    $order($details);
    expect(OrderItem::sole()->personalisation)->toBe($details);
});

test('Buy now carries the details to checkout, also through signing in', function () {
    $product = personalisedProduct();
    $listing = $product->variants->first()->listings->first();

    // A guest: the details wait in the session while they sign in
    lampPage($product)
        ->set('personalisationValues.names', 'Rahul & Priya')
        ->set('personalisationPhoto', photoUpload())
        ->call('buyNow')
        ->assertRedirect(route('login'));
    expect(session('pending_buy_now_personalisation.fields.0.value'))->toBe('Rahul & Priya');

    $user = User::factory()->create();
    $this->actingAs($user)->get(route('checkout.resume-buy-now'))->assertRedirect();

    $intent = CheckoutIntent::sole();
    expect($intent->lines[0]['personalisation']['fields'][0]['value'])->toBe('Rahul & Priya');

    // Buying again with new details updates the same intent
    app(CheckoutIntentService::class)->createOrReuseBuyNowIntent($user, $listing->id, 1, ['fields' => [['key' => 'names', 'label' => 'Names', 'type' => 'text', 'value' => 'New Names']]]);
    expect(CheckoutIntent::sole()->lines[0]['personalisation']['fields'][0]['value'])->toBe('New Names');
});

test('a photo is only served through a valid signed link, and only from the personalisation folder', function () {
    $product = personalisedProduct();
    $details = app(PersonalisationService::class)->capture($product, ['names' => 'Rahul & Priya'], ['photo' => photoUpload()]);
    $path = collect($details['fields'])->firstWhere('key', 'photo')['value'];

    $this->get(app(PersonalisationService::class)->photoUrl($path))->assertOk();
    $this->get(route('personalisation.photo', ['path' => $path]))->assertForbidden();

    Storage::disk('local')->put('secrets/.env', 'APP_KEY=x');
    $this->get(URL::temporarySignedRoute('personalisation.photo', now()->addHour(), ['path' => 'secrets/.env']))->assertNotFound();
});

test('products sold as they are show no personalisation form', function () {
    $product = makeSearchableProduct(['title' => 'Plain Lamp'])->fresh(['variants']);

    lampPage($product)->assertDontSee('Personalise it')->call('addToCart')->assertHasNoErrors();
    expect(CartItem::sole()->personalisation)->toBeNull();
});
