<?php

use App\Content\Enums\PageStatus;
use App\Content\Enums\PageType;
use App\Content\Enums\SectionVisibility;
use App\Content\Models\ContentPage;
use App\Content\Models\ContentSection;
use App\Models\Admin;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;

/*
| Pages made when the site was set up keep their text as content_markdown. The editor must show that text, and
| saving keeps it under content, which the page reads first.
*/

test('the editor shows the text of an older rich text section and saves it as content', function () {
    Artisan::call('permissions:sync');
    $admin = Admin::factory()->create();
    $admin->givePermissionTo([AdminPermissions::PAGES_VIEW, AdminPermissions::PAGES_MANAGE]);

    $page = ContentPage::create(['title' => 'Terms', 'slug' => 'terms-test', 'type' => PageType::Static, 'status' => PageStatus::Draft]);
    $section = ContentSection::create([
        'page_id' => $page->id,
        'type' => 'rich_text',
        'schema_version' => 1,
        'position' => 1,
        'visibility' => SectionVisibility::All,
        'settings' => ['content_markdown' => '# Terms and conditions', 'max_width' => '4xl'],
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test('pages::admin.content.page-builder', ['page' => $page])
        ->call('editSection', $section->id)
        ->assertSet('editingSettings.content', '# Terms and conditions')
        ->set('editingSettings.content', '# Terms, updated')
        ->call('saveEditingSection')
        ->assertHasNoErrors();

    expect($section->fresh()->settings['content'])->toBe('# Terms, updated')
        ->and($section->fresh()->settings)->not->toHaveKey('content_markdown');
});
