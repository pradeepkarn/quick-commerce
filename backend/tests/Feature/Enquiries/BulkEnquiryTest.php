<?php

use App\Enquiries\Enums\EnquiryStatus;
use App\Enquiries\Models\Enquiry;
use App\Helpdesk\Enums\TicketCategory;
use App\Helpdesk\Models\SupportTicket;
use App\Mail\EnquiryReceivedMail;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * Bulk and corporate enquiries (docs/prompts/bulk-orders.md).
 */
beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    $this->lamp = makeSearchableProduct(['title' => 'Couple Photo Night Lamp']);
});

function enquiryForm(?User $user = null): Testable
{
    $page = $user ? Livewire::actingAs($user)->test('pages::storefront.bulk-orders') : Livewire::test('pages::storefront.bulk-orders');

    return $page
        ->set('kind', 'company')
        ->set('companyName', 'Acme Tech Pvt Ltd')
        ->set('gstin', '27abcde1234f1z5')
        ->set('needsPo', true)
        ->set('occasion', 'festival')
        ->set('quantity', 50)
        ->set('personalisation', 'each')
        ->set('neededBy', now()->addDays(20)->toDateString())
        ->set('delivery', 'many')
        ->set('deliveryCount', 12)
        ->set('deliveryCities', 'Pune, Mumbai')
        ->set('budget', 500)
        ->set('packaging', 'box')
        ->set('notes', 'Diwali gifts for our team');
}

test('the page explains bulk orders and is ready for search', function () {
    $html = $this->get(route('bulk-orders'))->assertOk()
        ->assertSee('Bulk and corporate gifts, made personal')
        ->assertSeeHtml('data-test="enquiry-form"')
        ->getContent();

    expect($html)->toContain('<link rel="canonical" href="'.route('bulk-orders').'"')
        ->and($html)->toContain('"@type":"FAQPage"')
        ->and($html)->toContain('<title>Bulk &amp; Corporate Gifts: Personalised Lamps - '.e(brand_name()).'</title>');

    Cache::forget('sitemap.pages');
    $this->get(route('sitemap.pages'))->assertOk()->assertSee(route('bulk-orders'), false);
});

test('a signed-in customer sends a company enquiry with files; it opens a support case and tells the team', function () {
    $customer = User::factory()->create(['name' => 'Asha Verma']);
    $staff = Admin::factory()->superAdmin()->create();

    enquiryForm($customer)
        ->set('productSearch', 'couple')
        ->call('addProduct', $this->lamp->id)
        ->set('logo', UploadedFile::fake()->image('logo.png', 400, 400))
        ->set('namesList', UploadedFile::fake()->createWithContent('names.csv', "Name\nRavi\nMeena\n"))
        ->set('references', [UploadedFile::fake()->image('idea.jpg')])
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect();

    $enquiry = Enquiry::sole();
    expect($enquiry->reference)->toBe('ENQ-'.now()->year.'-0001')
        ->and($enquiry->user_id)->toBe($customer->id)
        ->and($enquiry->gstin)->toBe('27ABCDE1234F1Z5')
        ->and($enquiry->needs_po)->toBeTrue()
        ->and($enquiry->products)->toBe([['product_id' => $this->lamp->id, 'title' => 'Couple Photo Night Lamp']])
        ->and($enquiry->delivery_count)->toBe(12)
        ->and($enquiry->status)->toBe(EnquiryStatus::New)
        ->and(collect($enquiry->files)->pluck('kind')->all())->toBe(['logo', 'names', 'reference']);
    foreach ($enquiry->files as $file) {
        expect($file['path'])->toStartWith('enquiries/'.$enquiry->id.'/');
        Storage::disk('local')->assertExists($file['path']);
    }

    $ticket = SupportTicket::sole();
    expect($ticket->category)->toBe(TicketCategory::BulkEnquiry)
        ->and($ticket->user_id)->toBe($customer->id)
        ->and($enquiry->ticket_number)->toBe($ticket->ticket_number)
        ->and($ticket->messages()->first()->body)->toContain('Acme Tech Pvt Ltd')->toContain('Pieces: 50')->toContain('Couple Photo Night Lamp');

    Mail::assertQueued(EnquiryReceivedMail::class, fn ($mail) => $mail->hasTo($staff->email) && $mail->enquiry->is($enquiry));
});

test('the answers are checked', function (string $field, mixed $value, string $errorKey) {
    $customer = User::factory()->create();

    enquiryForm($customer)
        ->call('addProduct', $this->lamp->id)
        ->set($field, $value)
        ->call('submit')
        ->assertHasErrors($errorKey);

    expect(Enquiry::count())->toBe(0);
})->with([
    'fewer than 10' => ['quantity', 5, 'quantity'],
    'company without a name' => ['companyName', '', 'company_name'],
    'bad GSTIN' => ['gstin', '12345', 'gstin'],
    'date too soon' => ['neededBy', now()->addDay()->toDateString(), 'needed_by'],
    'phone number in notes' => ['notes', 'Call me on 98765 43210', 'notes'],
    'no occasion' => ['occasion', '', 'occasion'],
]);

test('a design must be picked or described, and an event enquiry leaves the company fields out', function () {
    $customer = User::factory()->create();

    enquiryForm($customer)->call('submit')->assertHasErrors('product_ids');

    enquiryForm($customer)
        ->set('kind', 'personal')
        ->set('customDesign', 'Round lamp with the couple names')
        ->call('submit')
        ->assertHasNoErrors();

    $enquiry = Enquiry::sole();
    expect($enquiry->kind)->toBe('personal')
        ->and($enquiry->company_name)->toBeNull()
        ->and($enquiry->gstin)->toBeNull()
        ->and($enquiry->needs_po)->toBeFalse();
});

test('a visitor signs in at the end and keeps the answers and files', function () {
    enquiryForm()
        ->call('addProduct', $this->lamp->id)
        ->set('logo', UploadedFile::fake()->image('logo.png'))
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('login'));

    expect(Enquiry::count())->toBe(0)
        ->and(session('url.intended'))->toBe(route('bulk-orders').'#enquiry-form');
    $draft = session('enquiry_draft');
    expect($draft['answers']['companyName'])->toBe('Acme Tech Pvt Ltd')
        ->and($draft['files'][0]['kind'])->toBe('logo');
    Storage::disk('local')->assertExists($draft['files'][0]['path']);

    $customer = User::factory()->create();
    Livewire::actingAs($customer)->test('pages::storefront.bulk-orders')
        ->assertSet('companyName', 'Acme Tech Pvt Ltd')
        ->assertSet('quantity', 50)
        ->assertSet('productIds', [$this->lamp->id])
        ->assertSeeHtml('data-test="draft-restored"')
        ->assertSeeHtml('data-test="draft-files"')
        ->call('submit')
        ->assertHasNoErrors();

    $enquiry = Enquiry::sole();
    expect($enquiry->user_id)->toBe($customer->id)
        ->and($enquiry->files[0]['path'])->toStartWith('enquiries/'.$enquiry->id.'/')
        ->and(session('enquiry_draft'))->toBeNull();
    Storage::disk('local')->assertMissing($draft['files'][0]['path']);
});

test('the team lists enquiries by status, reads the sheet, downloads files and sets the status', function () {
    $staff = Admin::factory()->superAdmin()->create();
    $customer = User::factory()->create();
    enquiryForm($customer)->call('addProduct', $this->lamp->id)->set('logo', UploadedFile::fake()->image('logo.png'))->call('submit');
    $enquiry = Enquiry::sole();

    $this->actingAs($staff, 'admin')->get(route('admin.enquiries.index'))->assertOk()->assertSee($enquiry->reference);
    $this->actingAs($staff, 'admin')->get(route('admin.support.index'))->assertOk()->assertSeeHtml('data-test="enquiries-link"');

    $this->actingAs($staff, 'admin')->get(route('admin.enquiries.show', $enquiry))->assertOk()
        ->assertSee('Acme Tech Pvt Ltd')->assertSee('27ABCDE1234F1Z5')->assertSee('Couple Photo Night Lamp')
        ->assertSeeHtml('data-test="ticket-link"');

    $download = $this->actingAs($staff, 'admin')->get(route('admin.enquiries.file', [$enquiry, 0]));
    $download->assertOk();
    expect($download->headers->get('content-disposition'))->toContain('attachment')
        ->and($download->headers->get('content-type'))->toBe('application/octet-stream');

    Livewire::actingAs($staff, 'admin')->test('pages::admin.enquiry-show', ['enquiry' => $enquiry])
        ->call('setStatus', 'in_discussion');
    expect($enquiry->fresh()->status)->toBe(EnquiryStatus::InDiscussion);

    $list = Livewire::actingAs($staff, 'admin')->test('pages::admin.enquiries');
    expect($list->instance()->counts)->toBe(['in_discussion' => 1]);
});

test('only admins who can see support open enquiries, and customers never reach them', function () {
    $customer = User::factory()->create();
    enquiryForm($customer)->call('addProduct', $this->lamp->id)->call('submit');
    $enquiry = Enquiry::sole();

    $this->actingAs(Admin::factory()->create(), 'admin')->get(route('admin.enquiries.show', $enquiry))->assertForbidden();
    $this->actingAs($customer)->get(route('admin.enquiries.index'))->assertRedirect();
});

test('the normal support form does not offer the enquiry topic', function () {
    expect(TicketCategory::forCustomers())->not->toContain(TicketCategory::BulkEnquiry);
});
