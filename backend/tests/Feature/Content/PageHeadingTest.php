<?php

use App\Content\Enums\PageStatus;
use App\Content\Enums\PageType;
use App\Content\Enums\SectionVisibility;
use App\Content\Models\ContentPage;
use App\Content\Models\ContentSection;
use App\Content\Services\PagePublishService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A published static page with one rich-text section.
 */
function publishedStaticPage(string $markdown): ContentPage
{
    $page = ContentPage::create(['title' => 'Shipping Policy', 'slug' => 'shipping-policy', 'type' => PageType::Static, 'status' => PageStatus::Draft]);

    ContentSection::create([
        'page_id' => $page->id,
        'type' => 'rich_text',
        'schema_version' => 1,
        'position' => 1,
        'visibility' => SectionVisibility::All,
        'settings' => ['content_markdown' => $markdown],
    ]);

    app(PagePublishService::class)->publish($page);

    return $page;
}

test('a CMS page whose sections have no h1 gets one invisible h1 with the page title', function () {
    publishedStaticPage("## Delivery times\n\nOrders ship within two days.");

    $html = $this->get(route('content.page', ['slug' => 'shipping-policy']))->assertOk()->getContent();

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain('<h1 class="sr-only">Shipping Policy</h1>');
});

test('a CMS page whose rich text already has an h1 gets no second one', function () {
    publishedStaticPage("# Our shipping policy\n\nOrders ship within two days.");

    $html = $this->get(route('content.page', ['slug' => 'shipping-policy']))->assertOk()->getContent();

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->not->toContain('class="sr-only">Shipping Policy');
});
