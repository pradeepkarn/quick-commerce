<?php

use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

/*
| Upload previews are served from the site's own address, so an SVG (which can carry scripts) is never previewed.
*/

test('an SVG upload gets no preview link and does not break the page; a photo still previews', function () {
    $user = User::factory()->create();
    SellerProfile::factory()->withStore()->approved()->create(['user_id' => $user->id]);

    $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(document.domain)</script></svg>');

    Livewire::actingAs($user)
        ->test('pages::seller.profile')
        ->set('logo', $svg)
        ->assertOk()
        ->assertDontSeeHtml('New Logo Preview');

    Livewire::actingAs($user)
        ->test('pages::seller.profile')
        ->set('logo', UploadedFile::fake()->image('logo.png', 200, 200))
        ->assertOk()
        ->assertSeeHtml('New Logo Preview');

    expect(config('livewire.temporary_file_upload.preview_mimes'))->not->toContain('svg');
});
