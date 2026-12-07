<?php

use App\Catalog\Models\PackRead;
use App\Catalog\PhotoRead\PackFields;
use App\Models\Admin;
use App\Support\AdminPermissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// Snap to add admin page (T6): test reads on your own packs before switching it on, and the spend. Gemini is faked.

beforeEach(function () {
    Artisan::call('permissions:sync');
    Storage::fake('public');
    config([
        'photo_read.enabled' => false,
        'photo_read.provider' => 'gemini',
        'photo_read.model' => null,
        'photo_read.providers.gemini.key' => 'test-key',
    ]);

    $this->admin = Admin::factory()->create();
    $role = Role::findOrCreate('Catalog QC', 'admin');
    $role->syncPermissions([AdminPermissions::CATALOG_QC]);
    $this->admin->assignRole($role);
});

function fakeGeminiRead(array $fields): void
{
    $all = [];
    foreach (array_keys(PackFields::FIELDS) as $name) {
        $all[$name] = $fields[$name] ?? ['value' => null, 'sure' => false];
    }
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
        'candidates' => [['content' => ['parts' => [['text' => json_encode($all)]]], 'finishReason' => 'STOP']],
        'usageMetadata' => ['promptTokenCount' => 8000, 'candidatesTokenCount' => 500, 'thoughtsTokenCount' => 1500],
    ])]);
}

test('a test read works while Snap to add is off for sellers, shows every field and is counted in the spend', function () {
    fakeGeminiRead([
        'name' => ['value' => 'Dairy Milk Chocolate', 'sure' => true],
        'mrp' => ['value' => '50', 'sure' => false],
    ]);

    Livewire::actingAs($this->admin, 'admin')
        ->test('pages::admin.catalog.photo-reads')
        ->assertSee('Off')
        ->assertSee('PHOTO_READ_ENABLED=true')
        ->set('photos', [UploadedFile::fake()->image('front.jpg', 800, 600)])
        ->call('read')
        ->assertHasNoErrors()
        ->assertSet('failure', null)
        ->assertSee('Dairy Milk Chocolate')
        ->assertSee('₹50.00')
        ->assertSee('Check')
        // 8000 × 0.75 + 2000 × 3.75 = 13,500 millionths of a dollar
        ->assertSee('$0.0135');

    $read = PackRead::query()->sole();
    expect($read->source)->toBe(PackRead::SOURCE_ADMIN_TEST)
        ->and($read->admin_id)->toBe($this->admin->id)
        ->and($read->seller_profile_id)->toBeNull()
        ->and($read->cost_micro_usd)->toBe(13500);
});

test('without a key the page says how to set it up and sends nothing', function () {
    Http::fake();
    config(['photo_read.providers.gemini.key' => '']);

    Livewire::actingAs($this->admin, 'admin')
        ->test('pages::admin.catalog.photo-reads')
        ->assertSee('GEMINI_API_KEY')
        ->set('photos', [UploadedFile::fake()->image('front.jpg')])
        ->call('read')
        ->assertSet('failure', 'No API key: set GEMINI_API_KEY in the server .env (paid tier).');

    Http::assertNothingSent();
    expect(PackRead::query()->count())->toBe(0);
});

test('staff without catalog QC cannot open the page', function () {
    $other = Admin::factory()->create();
    $this->actingAs($other, 'admin')->get(route('admin.catalog.photo-reads'))->assertForbidden();
    $this->actingAs($this->admin, 'admin')->get(route('admin.catalog.photo-reads'))->assertOk()->assertSee('Snap to add');
});
