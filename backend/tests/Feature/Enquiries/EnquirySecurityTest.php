<?php

use App\Enquiries\Models\Enquiry;
use App\Enquiries\Services\EnquiryService;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The enquiry form's uploads and inputs are safe for the server and the site (docs/prompts/bulk-orders.md).
 */
beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    RateLimiter::clear('enquiry-submit:127.0.0.1');
    $this->lamp = makeSearchableProduct(['title' => 'Couple Photo Night Lamp']);
});

function safeEnquiry(?User $user = null): Testable
{
    $page = $user ? Livewire::actingAs($user)->test('pages::storefront.bulk-orders') : Livewire::test('pages::storefront.bulk-orders');

    return $page->set('kind', 'personal')->set('occasion', 'wedding')->set('quantity', 20)->set('personalisation', 'none')
        ->set('delivery', 'one')->set('packaging', 'standard')->set('customDesign', 'Round lamp');
}

test('the browser cannot change the kept files, so no one can point them at another file', function () {
    Storage::disk('local')->put('support_attachments/secret/invoice.pdf', 'private');

    safeEnquiry()->set('draftFiles', [['kind' => 'logo', 'path' => 'support_attachments/secret/invoice.pdf', 'name' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 7]]);
})->throws(CannotUpdateLockedPropertyException::class);

test('kept files outside the visitor\'s own draft folder are ignored and never moved or deleted', function () {
    Storage::disk('local')->put('support_attachments/secret/invoice.pdf', 'private');
    Storage::disk('local')->put('enquiry-drafts/OTHERVISITORTOKEN0000000000000000/logo-a.png', 'png');
    session()->put('enquiry_draft', [
        'token' => 'MYTOKEN0000000000000000000000000',
        'answers' => ['kind' => 'personal', 'occasion' => 'wedding', 'quantity' => 20, 'personalisation' => 'none', 'customDesign' => 'Round lamp'],
        'files' => [
            ['kind' => 'logo', 'path' => 'support_attachments/secret/invoice.pdf', 'name' => 'a.pdf', 'mime' => 'application/pdf', 'size' => 7],
            ['kind' => 'logo', 'path' => 'enquiry-drafts/OTHERVISITORTOKEN0000000000000000/logo-a.png', 'name' => 'b.png', 'mime' => 'image/png', 'size' => 3],
            ['kind' => 'logo', 'path' => 'enquiry-drafts/MYTOKEN0000000000000000000000000/../../support_attachments/secret/invoice.pdf', 'name' => 'c.pdf', 'mime' => 'application/pdf', 'size' => 7],
        ],
    ]);

    $customer = User::factory()->create();
    Livewire::actingAs($customer)->test('pages::storefront.bulk-orders')
        ->assertSet('draftFiles', [])
        ->call('submit')
        ->assertHasNoErrors();

    expect(Enquiry::sole()->files)->toBe([]);
    Storage::disk('local')->assertExists(['support_attachments/secret/invoice.pdf', 'enquiry-drafts/OTHERVISITORTOKEN0000000000000000/logo-a.png']);
});

test('only allowed file types are accepted, by name and by content', function (string $field, UploadedFile $file) {
    safeEnquiry(User::factory()->create())->set($field, $file)->call('submit')->assertHasErrors($field);

    expect(Enquiry::count())->toBe(0);
})->with([
    'text pretending to be a picture' => fn () => ['logo', UploadedFile::fake()->createWithContent('logo.png', 'this is not an image, it is a script')],
    'a picture named as a script' => fn () => ['logo', UploadedFile::fake()->image('logo.php')],
    'an old Excel file (macros)' => fn () => ['namesList', UploadedFile::fake()->create('names.xls', 10, 'application/vnd.ms-excel')],
    'an executable' => fn () => ['namesList', UploadedFile::fake()->create('names.exe', 10, 'application/x-msdownload')],
    'an HTML page' => fn () => ['logo', UploadedFile::fake()->createWithContent('logo.html', '<script>alert(1)</script>')],
]);

test('stored files get a random name and an extension from their content, and a safe display name', function () {
    safeEnquiry(User::factory()->create())
        ->set('logo', UploadedFile::fake()->image('../../My "Logo"<b>.PNG'))
        ->call('submit')
        ->assertHasNoErrors();

    $file = Enquiry::sole()->files[0];
    expect($file['path'])->toMatch('#^enquiries/\d+/logo-[A-Za-z0-9]{16}\.png$#')
        ->and($file['name'])->toBe('My _Logo_b_.PNG')
        ->and(EnquiryService::safeName('..\\..\\evil.png'))->toBe('evil.png');
});

test('sending is limited to 10 tries an hour', function () {
    $customer = User::factory()->create();
    $page = safeEnquiry($customer);
    foreach (range(1, 10) as $n) {
        $page->set('quantity', 5)->call('submit');
    }

    $page->set('quantity', 20)->call('submit')->assertHasErrors('form');
    expect(Enquiry::count())->toBe(0);
    RateLimiter::clear('enquiry-submit:'.$customer->id);
});

test('unsent drafts older than two days are deleted, recent ones kept', function () {
    Storage::disk('local')->put('enquiry-drafts/OLDTOKEN/logo-a.png', 'x');
    Storage::disk('local')->put('enquiry-drafts/NEWTOKEN/logo-b.png', 'x');
    touch(Storage::disk('local')->path('enquiry-drafts/OLDTOKEN/logo-a.png'), now()->subDays(3)->getTimestamp());

    $this->artisan('enquiries:prune-drafts')->assertSuccessful();

    Storage::disk('local')->assertMissing('enquiry-drafts/OLDTOKEN/logo-a.png');
    Storage::disk('local')->assertExists('enquiry-drafts/NEWTOKEN/logo-b.png');
});

test('a made-up status is refused, and a file outside the enquiry is never downloaded', function () {
    $admin = Admin::factory()->superAdmin()->create();
    $customer = User::factory()->create();
    safeEnquiry($customer)->call('submit');
    $enquiry = Enquiry::sole();

    Livewire::actingAs($admin, 'admin')->test('pages::admin.enquiry-show', ['enquiry' => $enquiry])
        ->call('setStatus', 'hacked')->assertStatus(422);

    Storage::disk('local')->put('support_attachments/secret/invoice.pdf', 'private');
    $enquiry->forceFill(['files' => [['kind' => 'logo', 'path' => 'support_attachments/secret/invoice.pdf', 'name' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 7]]])->save();
    $this->actingAs($admin, 'admin')->get(route('admin.enquiries.file', [$enquiry, 0]))->assertNotFound();
});
