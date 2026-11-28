<?php

use App\Blog\Enums\BlogPostStatus;
use App\Blog\Models\BlogPost;
use App\Blog\Models\BlogTag;
use App\Content\Services\MediaUploadService;
use App\Models\Admin;
use App\Support\AdminPermissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Artisan::call('permissions:sync');
    Storage::fake('public');
});

/**
 * Staff with only these blog permissions.
 *
 * @param  list<string>  $permissions
 */
function blogStaff(array $permissions): Admin
{
    $admin = Admin::factory()->create();
    $role = Role::findOrCreate('Blog '.implode(' ', $permissions), 'admin');
    $role->syncPermissions($permissions);
    $admin->assignRole($role);

    return $admin;
}

function tagged(BlogPost $post, string ...$names): BlogPost
{
    $post->tags()->sync(collect($names)->map(fn ($n) => BlogTag::findOrCreateByName($n)->id)->all());

    return $post;
}

test('only published posts with a past date are on the blog', function () {
    $live = BlogPost::factory()->published('-2 days')->create(['title' => 'Wooden toys for toddlers']);
    $newer = BlogPost::factory()->published('-1 hour')->create(['title' => 'Return gifts under 200']);
    $draft = BlogPost::factory()->create(['title' => 'Secret draft post']);
    $scheduled = BlogPost::factory()->scheduled()->create(['title' => 'Diwali gift guide coming']);

    $this->get(route('blog.index'))->assertOk()
        ->assertSeeInOrder(['Return gifts under 200', 'Wooden toys for toddlers'])
        ->assertDontSee('Secret draft post')
        ->assertDontSee('Diwali gift guide coming');

    $this->get($live->url())->assertOk()->assertSee('Wooden toys for toddlers');
    $this->get(route('blog.show', ['slug' => $draft->slug]))->assertNotFound();
    $this->get(route('blog.show', ['slug' => $scheduled->slug]))->assertNotFound();

    // Its time comes: the scheduled post goes live on its own
    $this->travelTo(now()->addDays(4));
    $this->get(route('blog.show', ['slug' => $scheduled->slug]))->assertOk();
});

test('a post page has its SEO, structured data and a safe body', function () {
    $media = app(MediaUploadService::class)->upload(UploadedFile::fake()->image('cover.jpg', 1200, 630), 'Rainbow stacking rings on a table');
    $post = tagged(BlogPost::factory()->published()->create([
        'title' => 'Best first toys for babies',
        'slug' => 'first-toys-for-babies',
        'excerpt' => 'Simple toys that grow with your baby.',
        'body' => "# A big heading\n\nRead [the guide](https://example.org/guide) and [our shop](".url('/products').").\n\n<script>alert(1)</script>\n\n[[product:UP123]]\n\nPlain text after.",
        'cover_media_id' => $media->id,
        'seo_title' => 'First toys for babies: a parent guide',
    ]), 'Baby toys');

    $html = $this->get($post->url())->assertOk()->getContent();

    expect($html)
        ->toContain('<title>First toys for babies: a parent guide')
        ->toContain('<meta name="description" content="Simple toys that grow with your baby.">')
        ->toContain('<link rel="canonical" href="'.$post->url().'">')
        ->toContain('<meta property="og:type" content="article">')
        ->toContain('"@type":"BlogPosting"')
        ->toContain('"@type":"BreadcrumbList"')
        ->toContain('"keywords":"Baby toys"')
        ->toContain('Rainbow stacking rings on a table')
        // The title is the only h1; body headings start at h2
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain('<h2>A big heading</h2>')
        ->not->toContain('<script>alert(1)</script>')
        ->not->toContain('[[product:UP123]]')
        ->toContain('<a href="https://example.org/guide" rel="nofollow noopener" target="_blank">')
        ->toContain('<a href="'.url('/products').'">');

    $post->update(['noindex' => true]);
    expect($this->get($post->url())->getContent())->toContain('<meta name="robots" content="noindex');
});

test('tag pages list their posts and stay out of search engines until they have three', function () {
    foreach (['One', 'Two'] as $n) {
        tagged(BlogPost::factory()->published()->create(['title' => "Gift post {$n}"]), 'Gift ideas');
    }
    tagged(BlogPost::factory()->create(['title' => 'Gift draft']), 'Gift ideas');
    $tag = BlogTag::where('slug', 'gift-ideas')->sole();

    $page = $this->get($tag->url())->assertOk()->assertSee('Gift post One')->assertDontSee('Gift draft');
    expect($page->getContent())->toContain('noindex');
    $this->get(route('sitemap.blog'))->assertDontSee($tag->url());

    tagged(BlogPost::factory()->published()->create(['title' => 'Gift post Three']), 'Gift ideas');
    expect($this->get($tag->url())->getContent())->not->toContain('content="noindex');
    $this->get(route('sitemap.blog'))->assertSee($tag->url());

    // A tag with nothing published is not a page
    tagged(BlogPost::factory()->create(), 'Only drafts');
    $this->get(route('blog.tag', ['slug' => 'only-drafts']))->assertNotFound();
});

test('the blog sitemap lists live posts that search engines may index', function () {
    $live = BlogPost::factory()->published()->create();
    $hidden = BlogPost::factory()->published()->create(['noindex' => true]);
    $draft = BlogPost::factory()->create();
    $scheduled = BlogPost::factory()->scheduled()->create();

    $this->get(route('sitemap.blog'))->assertOk()
        ->assertSee(route('blog.index'))
        ->assertSee($live->url())
        ->assertDontSee($hidden->slug)
        ->assertDontSee($draft->slug)
        ->assertDontSee($scheduled->slug);
    $this->get(route('sitemap.index'))->assertSee(route('sitemap.blog'));
});

test('a writer saves drafts with tags and a cover but cannot publish or change live posts', function () {
    $writer = blogStaff([AdminPermissions::BLOG_VIEW, AdminPermissions::BLOG_MANAGE]);

    $editor = Livewire::actingAs($writer, 'admin')->test('pages::admin.blog.post-editor')
        ->set('title', 'Rainy day games for kids')
        ->assertSet('slug', 'rainy-day-games-for-kids')
        ->set('body', "## Indoor fun\n\nBuild a fort, then play shop with your toys.")
        ->set('tagsInput', 'Play ideas, rainy days , Play ideas')
        ->set('coverUpload', UploadedFile::fake()->image('cover.jpg', 1200, 630))
        ->call('save')
        ->assertHasErrors('coverAlt')
        ->set('coverAlt', 'Children building a blanket fort')
        ->call('save')
        ->assertHasNoErrors();

    $post = BlogPost::sole();
    expect($post->status)->toBe(BlogPostStatus::Draft)
        ->and($post->author_admin_id)->toBe($writer->id)
        ->and($post->tags->pluck('name')->all())->toBe(['Play ideas', 'rainy days'])
        ->and($post->cover->alt_text)->toBe('Children building a blanket fort');

    // The cover is in use, so the media library will not delete it
    expect(fn () => app(MediaUploadService::class)->delete($post->cover))->toThrow(DomainException::class);

    $editor = Livewire::actingAs($writer, 'admin')->test('pages::admin.blog.post-editor', ['post' => $post])
        ->assertDontSee('Publish now');
    $editor->call('publishNow')->assertForbidden();
    expect($post->fresh()->status)->toBe(BlogPostStatus::Draft);

    $post->update(['status' => BlogPostStatus::Published, 'published_at' => now()->subDay()]);
    Livewire::actingAs($writer, 'admin')->test('pages::admin.blog.post-editor', ['post' => $post->fresh()])
        ->set('title', 'Changed by a writer')
        ->call('save')
        ->assertForbidden();
    expect($post->fresh()->title)->toBe('Rainy day games for kids');
});

test('a publisher publishes, schedules, unpublishes and deletes posts', function () {
    $publisher = blogStaff([AdminPermissions::BLOG_VIEW, AdminPermissions::BLOG_MANAGE, AdminPermissions::BLOG_PUBLISH]);
    $post = BlogPost::factory()->create(['title' => 'Toy safety basics for parents']);

    $editor = Livewire::actingAs($publisher, 'admin')->test('pages::admin.blog.post-editor', ['post' => $post])
        ->call('publishNow')
        ->assertHasNoErrors();
    expect($post->fresh()->isVisible())->toBeTrue();
    $firstPublished = $post->fresh()->published_at;

    $editor->call('unpublish');
    expect($post->fresh()->status)->toBe(BlogPostStatus::Draft);

    $editor->set('publishAt', now()->subHour()->format('Y-m-d\TH:i'))->call('schedule')->assertHasErrors('publishAt');
    $editor->set('publishAt', now()->addDays(2)->timezone(config('app.timezone'))->format('Y-m-d\TH:i'))->call('schedule')->assertHasNoErrors();
    expect($post->fresh()->isScheduled())->toBeTrue();

    // Publishing again later keeps the first publish date once it is in the past
    $post->update(['status' => BlogPostStatus::Published, 'published_at' => $firstPublished]);
    Livewire::actingAs($publisher, 'admin')->test('pages::admin.blog.post-editor', ['post' => $post->fresh()])->call('publishNow');
    expect($post->fresh()->published_at->equalTo($firstPublished))->toBeTrue();

    Livewire::actingAs($publisher, 'admin')->test('pages::admin.blog.post-editor', ['post' => $post->fresh()])
        ->call('delete')
        ->assertRedirect(route('admin.blog.index'));
    expect(BlogPost::count())->toBe(0);
});

test('slugs are unique and checked, and the admin pages need the blog permissions', function () {
    BlogPost::factory()->create(['slug' => 'gift-ideas']);
    $writer = blogStaff([AdminPermissions::BLOG_VIEW, AdminPermissions::BLOG_MANAGE]);

    Livewire::actingAs($writer, 'admin')->test('pages::admin.blog.post-editor')
        ->set('title', 'Gift ideas')
        ->assertSet('slug', 'gift-ideas-2')
        ->set('slug', 'Bad Slug!')
        ->set('body', 'Long enough body text for a post.')
        ->call('save')
        ->assertHasErrors('slug');

    $viewer = blogStaff([AdminPermissions::BLOG_VIEW]);
    $this->actingAs($viewer, 'admin')->get(route('admin.blog.index'))->assertOk()->assertDontSee('New post');
    $this->actingAs($viewer, 'admin')->get(route('admin.blog.create'))->assertForbidden();

    $nobody = blogStaff([AdminPermissions::PAGES_VIEW]);
    $this->actingAs($nobody, 'admin')->get(route('admin.blog.index'))->assertForbidden();
});

test('staff manage tags', function () {
    $writer = blogStaff([AdminPermissions::BLOG_VIEW, AdminPermissions::BLOG_MANAGE]);
    $post = tagged(BlogPost::factory()->published()->create(), 'Wooden toys', 'Gifts');

    $page = Livewire::actingAs($writer, 'admin')->test('pages::admin.blog.tags')
        ->assertSee('Wooden toys')
        ->call('create')
        ->set('name', 'Montessori')
        ->call('save')
        ->assertHasNoErrors();
    expect(BlogTag::where('slug', 'montessori')->exists())->toBeTrue();

    $wooden = BlogTag::where('slug', 'wooden-toys')->sole();
    $page->call('edit', $wooden->id)->set('description', 'Toys made of wood.')->call('save');
    expect($wooden->fresh()->description)->toBe('Toys made of wood.');

    $page->call('delete', $wooden->id);
    expect($post->fresh()->tags->pluck('name')->all())->toBe(['Gifts']);
});
