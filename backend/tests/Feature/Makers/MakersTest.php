<?php

use App\Alerts\Models\OrderAlertSetting;
use App\Makers\Mail\MakerLeadMail;
use App\Makers\MakerConsentText;
use App\Makers\MakerService;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerConsent;
use App\Makers\Models\MakerSetting;
use App\Models\Admin;
use App\Support\AdminPermissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\Finder\Finder;

// docs/prompts/artisan-makers.md, A1: makers and their consent

/** Switch the module on for this test (its routes are added at boot, so add them here too). */
function makersOn(): void
{
    config(['makers.enabled' => true]);
    Route::group([], base_path('app/Makers/routes.php'));
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();
}

function makersAdmin(array $permissions): Admin
{
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create(['is_active' => true]);
    $role = Role::findOrCreate('Makers '.uniqid(), 'admin');
    $role->givePermissionTo($permissions);
    $admin->assignRole($role);

    return $admin->fresh();
}

function makerSignUpForm(array $override = [])
{
    $page = Livewire::test('pages::storefront.sell-handmade')
        ->set('name', 'Meena Devi')->set('groupName', 'Jai Maa SHG')->set('mobile', '+91 98765 43210')
        ->set('craft', 'Crochet toys')->set('district', 'Jhansi')->set('state', 'Uttar Pradesh')
        ->set('consent', true);
    foreach ($override as $field => $value) {
        $page->set($field, $value);
    }

    return $page;
}

function makerDetails(string $state = 'Uttar Pradesh'): array
{
    return ['name' => 'Asha', 'mobile' => '9812345678', 'craft' => 'Crochet', 'state' => $state];
}

beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    RateLimiter::clear('maker-signup:127.0.0.1');
    // The module never calls a courier (Ekart, Shiprocket) or any other outside service: any such call fails the test
    Http::preventStrayRequests();
});

test('the module code never calls a courier or any outside service', function () {
    foreach (Finder::create()->files()->in([base_path('app/Makers'), resource_path('views/pages/admin/makers')])->name('*.php') as $file) {
        expect($file->getContents())
            ->not->toMatch('/\bHttp::|App\\\\Shipping|Shiprocket|Ekart|ShipmentService|CarrierDriver/i', $file->getRelativePathname());
    }
});

test('switched off, the module adds no pages and no admin menu', function () {
    expect(Route::has('makers.sign-up'))->toBeFalse()->and(Route::has('admin.makers.index'))->toBeFalse();
    $this->get('/sell-handmade')->assertNotFound();

    $this->actingAs(makersAdmin([AdminPermissions::MAKERS_VIEW, AdminPermissions::ORDERS_VIEW]), 'admin')
        ->get(route('admin.orders.index'))->assertOk()->assertDontSeeHtml('data-test="admin-nav-makers"');
});

test('a maker signs up with their consent: saved as a lead with the exact wording, the owner is told', function () {
    makersOn();
    OrderAlertSetting::create(['recipients' => ['owner@example.com'], 'kinds' => ['makers']]);
    $this->get('/sell-handmade')->assertOk()->assertSee('अपना हाथ का बना सामान');

    makerSignUpForm(['consent' => false])->call('submit')->assertHasErrors('consent');
    expect(Maker::count())->toBe(0);

    makerSignUpForm(['photos' => [UploadedFile::fake()->image('toy.jpg')]])->call('submit')->assertHasNoErrors()->assertSet('sent', true);

    $maker = Maker::sole();
    expect($maker)->status->toBe(Maker::LEAD)->mobile->toBe('9876543210')->source->toBe('web_form')
        ->and($maker->photos)->toHaveCount(1);
    Storage::disk('local')->assertExists($maker->photos[0]);

    $consent = MakerConsent::sole();
    expect($consent)->action->toBe('given')->channel->toBe('web_form')->language->toBe('hi')
        ->wording_version->toBe(MakerConsentText::VERSION)->wording->toBe(MakerConsentText::text('hi'))
        ->ip->not->toBeNull();
    Mail::assertQueued(MakerLeadMail::class, fn ($m) => $m->hasTo('owner@example.com'));
});

test('signing up again with the same mobile updates the maker and records the consent again', function () {
    makersOn();
    makerSignUpForm()->call('submit');
    makerSignUpForm(['mobile' => '09876543210', 'craft' => 'Felt animals', 'lang' => 'en'])->call('submit')->assertHasNoErrors();

    expect(Maker::count())->toBe(1)->and(Maker::sole()->craft)->toBe('Felt animals')
        ->and(MakerConsent::count())->toBe(2)->and(MakerConsent::latest('id')->first()->language)->toBe('en');
});

test('a bad mobile is refused, the spam trap saves nothing, and sign-ups are limited per hour', function () {
    makersOn();
    makerSignUpForm(['mobile' => '12345'])->call('submit')->assertHasErrors('mobile');
    makerSignUpForm(['website' => 'spam.example'])->call('submit')->assertSet('sent', true);
    expect(Maker::count())->toBe(0);

    for ($i = 0; $i < 5; $i++) {
        makerSignUpForm(['mobile' => '987654321'.$i])->call('submit')->assertHasNoErrors();
    }
    makerSignUpForm(['mobile' => '9123456789'])->call('submit')->assertHasErrors('mobile');
    expect(Maker::count())->toBe(5);
});

test('admin adds a maker they called, with how they agreed and a photo of the signed form', function () {
    makersOn();
    $admin = makersAdmin([AdminPermissions::MAKERS_VIEW, AdminPermissions::MAKERS_MANAGE]);

    $page = Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.index')
        ->set('adding', true)
        ->set('form.name', 'Sarbojaya SHG')->set('form.mobile', '9433012345')->set('form.craft', 'Fabric dolls')->set('form.state', 'West Bengal')
        ->set('channel', 'paper')->set('proof', UploadedFile::fake()->image('form.jpg'));
    $page->call('add')->assertHasErrors('consentConfirmed');
    $page->set('consentConfirmed', true)->call('add')->assertHasNoErrors();

    $maker = Maker::sole();
    expect($maker)->status->toBe(Maker::ACTIVE)->source->toBe('admin')->created_by_admin_id->toBe($admin->id)
        ->tax_model->toBe('unregistered_handmade');
    expect(MakerConsent::sole())->channel->toBe('paper')->recorded_by_admin_id->toBe($admin->id)->proof_path->not->toBeNull();

    // The same mobile can't be added twice
    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.index')
        ->set('form.name', 'Someone else')->set('form.mobile', '9433012345')->set('form.craft', 'Dolls')->set('form.state', 'West Bengal')
        ->set('consentConfirmed', true)->call('add')->assertHasErrors('form.mobile');
});

test('payment details are checked and stored encrypted; same-state without GST is Haryana only', function () {
    makersOn();
    $makers = app(MakerService::class);
    $maker = $makers->addByAdmin(makerDetails(), 'phone_call', 'hi', makersAdmin([])->id);

    expect(fn () => $makers->update($maker, makerDetails(), ['pan' => 'BAD']))->toThrow(ValidationException::class);
    expect(fn () => $makers->update($maker, makerDetails(), ['tax_model' => 'unregistered_local']))->toThrow(DomainException::class, 'only for makers in Haryana');

    $makers->update($maker, makerDetails(), ['pan' => 'abcde1234f', 'bank_account_holder' => 'Asha Devi', 'bank_account_number' => '123456789012', 'bank_ifsc' => 'sbin0001234', 'tax_model' => 'unregistered_handmade']);
    $maker->refresh();
    expect($maker->pan)->toBe('ABCDE1234F')->and($maker->hasPaymentDetails())->toBeTrue()
        ->and(DB::table('makers')->value('pan'))->not->toContain('ABCDE1234F');
});

test('withdrawing consent deletes personal details and photos, keeps the proof, and consent rows never change', function () {
    makersOn();
    makerSignUpForm(['photos' => [UploadedFile::fake()->image('toy.jpg')], 'altMobile' => '9000000001', 'email' => 'meena@example.com'])->call('submit');
    $maker = Maker::sole();
    $photo = $maker->photos[0];
    $admin = makersAdmin([AdminPermissions::MAKERS_VIEW, AdminPermissions::MAKERS_MANAGE]);

    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.show', ['maker' => $maker])
        ->call('withdraw')->assertHasErrors('confirmWithdraw')
        ->set('withdrawChannel', 'whatsapp')->set('confirmWithdraw', true)->call('withdraw')->assertHasNoErrors();

    $maker->refresh();
    expect($maker)->status->toBe(Maker::WITHDRAWN)->email->toBeNull()->alt_mobile->toBeNull()->photos->toBeNull()
        ->name->toBe('Meena Devi')->mobile->toBe('9876543210');
    Storage::disk('local')->assertMissing($photo);
    expect(MakerConsent::latest('id')->first())->action->toBe('withdrawn')->channel->toBe('whatsapp');
    expect(fn () => MakerConsent::first()->update(['channel' => 'visit']))->toThrow(LogicException::class);
});

test('viewers see makers with payment details masked and cannot change them', function () {
    makersOn();
    $makers = app(MakerService::class);
    $maker = $makers->addByAdmin(makerDetails('Haryana'), 'visit', 'hi', makersAdmin([])->id);
    $makers->update($maker, makerDetails('Haryana'), ['pan' => 'ABCDE1234F', 'tax_model' => 'unregistered_local']);
    $viewer = makersAdmin([AdminPermissions::MAKERS_VIEW]);

    $this->actingAs($viewer, 'admin')->get(route('admin.makers.index'))->assertOk()->assertSee('Asha');
    $this->actingAs($viewer, 'admin')->get(route('admin.makers.show', $maker))->assertOk()
        ->assertSee('234F')->assertDontSee('ABCDE1234F');
    Livewire::actingAs($viewer, 'admin')->test('pages::admin.makers.show', ['maker' => $maker])->call('save')->assertForbidden();

    $this->actingAs(makersAdmin([AdminPermissions::ORDERS_VIEW]), 'admin')->get(route('admin.makers.index'))->assertForbidden();
});

test('admin closes the sign-up form: it shows the message and takes nothing; reopened, it works again', function () {
    makersOn();
    $admin = makersAdmin([AdminPermissions::MAKERS_VIEW, AdminPermissions::MAKERS_MANAGE]);

    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.rates')
        ->assertSeeHtml('data-test="signup-switch"')
        ->set('signupState', 'closed')->set('signupClosedMessage', 'Back after Diwali.')
        ->call('saveSignup')->assertHasNoErrors();
    expect(MakerSetting::sole()->signup_open)->toBeFalse();

    $this->get('/sell-handmade')->assertOk()->assertSeeHtml('data-test="maker-sign-up-closed"')->assertSee('Back after Diwali.')
        ->assertDontSeeHtml('data-test="maker-sign-up-send"');
    makerSignUpForm()->call('submit');
    expect(Maker::count())->toBe(0);

    // Closed with no message: the default, in the visitor's language
    MakerSetting::sole()->update(['signup_closed_message' => null]);
    $this->get('/sell-handmade')->assertSee('अभी नए साइन-अप बंद हैं');

    Livewire::actingAs($admin, 'admin')->test('pages::admin.makers.rates')->set('signupState', 'open')->call('saveSignup');
    makerSignUpForm()->call('submit')->assertHasNoErrors();
    expect(Maker::count())->toBe(1);

    Livewire::actingAs(makersAdmin([AdminPermissions::MAKERS_VIEW]), 'admin')->test('pages::admin.makers.rates')
        ->set('signupState', 'closed')->call('saveSignup')->assertForbidden();
});

test('the sign-up form asks for English letters and refuses names written in another script', function () {
    makersOn();

    makerSignUpForm(['name' => 'मीना देवी', 'district' => 'झाँसी'])->call('submit')
        ->assertHasErrors(['name', 'district'])->assertSee('अंग्रेज़ी (English) अक्षरों में लिखें।');
    expect(Maker::count())->toBe(0);

    makerSignUpForm()->call('setLang', 'en')->set('craft', 'क्रोशिया')->call('submit')
        ->assertHasErrors('craft')->assertSee('Write this in English letters.');

    makerSignUpForm()->assertSee('यह फ़ॉर्म अंग्रेज़ी (English) अक्षरों में भरें')->call('submit')->assertHasNoErrors();
    expect(Maker::sole()->name)->toBe('Meena Devi');
});
