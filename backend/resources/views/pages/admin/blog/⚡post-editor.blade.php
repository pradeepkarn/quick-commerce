<?php

use App\Blog\Enums\BlogPostStatus;
use App\Blog\Models\BlogPost;
use App\Blog\Models\BlogTag;
use App\Blog\Services\BlogEmbeds;
use App\Blog\Services\BlogPostService;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\Vertical;
use App\Content\Services\MediaUploadService;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.admin')] #[Title('Blog post')] class extends Component {
    use WithFileUploads;

    public ?int $postId = null;

    public string $title = '';
    public string $slug = '';
    public bool $slugTouched = false;
    public string $excerpt = '';
    public string $body = '';
    public string $tagsInput = '';
    public ?int $coverMediaId = null;
    public mixed $coverUpload = null;
    public string $coverAlt = '';
    public string $seoTitle = '';
    public string $seoDescription = '';
    public bool $noindex = false;

    // Publish date for scheduling, as the browser's datetime-local value in the site's timezone
    public string $publishAt = '';

    public string $tab = 'write';

    // "Add to post": find a product, category or vertical and insert its code at the cursor
    public string $pickerType = 'product';
    public string $pickerSearch = '';

    public function mount(?BlogPost $post = null): void
    {
        if (! $post?->exists) {
            return;
        }

        $this->postId = $post->id;
        $this->title = $post->title;
        $this->slug = $post->slug;
        $this->slugTouched = true;
        $this->excerpt = (string) $post->excerpt;
        $this->body = $post->body;
        $this->tagsInput = $post->tags->pluck('name')->implode(', ');
        $this->coverMediaId = $post->cover_media_id;
        $this->coverAlt = (string) $post->cover?->alt_text;
        $this->seoTitle = (string) $post->seo_title;
        $this->seoDescription = (string) $post->seo_description;
        $this->noindex = (bool) $post->noindex;
        $this->publishAt = $post->published_at?->timezone(config('app.timezone'))->format('Y-m-d\TH:i') ?? '';
    }

    #[Computed]
    public function post(): ?BlogPost
    {
        return $this->postId ? BlogPost::with(['tags', 'cover'])->find($this->postId) : null;
    }

    public function updatedTitle(): void
    {
        // The slug follows the title until someone edits it, and never changes once a post has been published
        if (! $this->slugTouched && ! $this->post?->published_at) {
            $this->slug = app(BlogPostService::class)->uniqueSlug($this->title, $this->postId);
        }
    }

    public function updatedSlug(): void
    {
        $this->slugTouched = true;
    }

    /**
     * Save without changing whether the post is live. Editing a published post changes it on the site, so that
     * needs the publish permission.
     */
    public function save(BlogPostService $service, MediaUploadService $media): void
    {
        $this->authorize(AdminPermissions::BLOG_MANAGE);
        if ($this->post?->status === BlogPostStatus::Published) {
            $this->authorize(AdminPermissions::BLOG_PUBLISH);
        }

        $this->persist($service, $media, $this->post?->status ?? BlogPostStatus::Draft, $this->post?->published_at);
        session()->flash('editor_status', 'Saved.');
    }

    public function publishNow(BlogPostService $service, MediaUploadService $media): void
    {
        $this->authorize(AdminPermissions::BLOG_MANAGE);
        $this->authorize(AdminPermissions::BLOG_PUBLISH);

        // A post published before keeps its first publish date
        $at = $this->post?->published_at && $this->post->published_at->isPast() ? $this->post->published_at : now();
        $post = $this->persist($service, $media, BlogPostStatus::Published, $at);
        AdminActivityLogger::log('blog.published', $post, ['title' => $post->title]);
        session()->flash('editor_status', 'Published. It is live on the blog.');
    }

    public function schedule(BlogPostService $service, MediaUploadService $media): void
    {
        $this->authorize(AdminPermissions::BLOG_MANAGE);
        $this->authorize(AdminPermissions::BLOG_PUBLISH);

        $this->validate(['publishAt' => ['required', 'date']], ['publishAt.required' => 'Pick the date and time to publish.']);
        $at = Carbon::parse($this->publishAt, config('app.timezone'));
        if ($at->isPast()) {
            $this->addError('publishAt', 'Pick a time in the future, or use Publish now.');

            return;
        }

        $post = $this->persist($service, $media, BlogPostStatus::Published, $at);
        AdminActivityLogger::log('blog.scheduled', $post, ['title' => $post->title, 'at' => $at->toIso8601String()]);
        session()->flash('editor_status', 'Scheduled. It goes live on its own at that time.');
    }

    public function unpublish(): void
    {
        $this->authorize(AdminPermissions::BLOG_PUBLISH);

        $post = $this->post;
        if (! $post) {
            return;
        }

        $post->update(['status' => BlogPostStatus::Draft]);
        AdminActivityLogger::log('blog.unpublished', $post, ['title' => $post->title]);
        unset($this->post);
        session()->flash('editor_status', 'Taken off the blog. It is a draft again.');
    }

    public function delete(): void
    {
        $this->authorize(AdminPermissions::BLOG_PUBLISH);

        $post = $this->post;
        if (! $post) {
            return;
        }

        AdminActivityLogger::log('blog.deleted', $post, ['title' => $post->title, 'slug' => $post->slug]);
        $post->delete();

        session()->flash('status', "Post [{$post->title}] deleted.");
        $this->redirect(route('admin.blog.index'), navigate: true);
    }

    public function removeCover(): void
    {
        $this->authorize(AdminPermissions::BLOG_MANAGE);
        $this->coverMediaId = null;
        $this->coverUpload = null;
        $this->coverAlt = '';
    }

    protected function persist(BlogPostService $service, MediaUploadService $media, BlogPostStatus $status, ?CarbonInterface $publishedAt): BlogPost
    {
        $this->slug = trim($this->slug) !== '' ? trim($this->slug) : $service->uniqueSlug($this->title, $this->postId);

        $this->validate([
            'title' => ['required', 'string', 'min:5', 'max:160'],
            'slug' => ['required', 'string', 'max:180', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('blog_posts', 'slug')->ignore($this->postId)],
            'excerpt' => ['nullable', 'string', 'max:300'],
            'body' => ['required', 'string', 'min:20', 'max:100000'],
            'tagsInput' => ['nullable', 'string', 'max:500'],
            'coverUpload' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'coverAlt' => [$this->coverUpload ? 'required' : 'nullable', 'string', 'max:255'],
            'seoTitle' => ['nullable', 'string', 'max:70'],
            'seoDescription' => ['nullable', 'string', 'max:160'],
        ], [
            'slug.regex' => 'Use lowercase letters, numbers and single hyphens only.',
            'coverAlt.required' => 'Describe the cover image for people who cannot see it.',
        ]);

        if ($this->coverUpload) {
            $this->coverMediaId = $media->upload($this->coverUpload, $this->coverAlt)->id;
            $this->coverUpload = null;
        }

        $data = [
            'title' => trim($this->title),
            'slug' => $this->slug,
            'excerpt' => trim($this->excerpt) ?: null,
            'body' => $this->body,
            'cover_media_id' => $this->coverMediaId,
            'status' => $status,
            'published_at' => $publishedAt,
            'seo_title' => trim($this->seoTitle) ?: null,
            'seo_description' => trim($this->seoDescription) ?: null,
            'noindex' => $this->noindex,
        ];

        $post = $this->post;
        if ($post) {
            $post->update($data);
        } else {
            $post = BlogPost::create($data + ['author_admin_id' => Auth::guard('admin')->id()]);
            $this->postId = $post->id;
        }

        $service->syncTags($post, BlogPostService::parseTagNames($this->tagsInput));
        app(BlogEmbeds::class)->syncProducts($post);
        $this->slugTouched = true;
        $this->publishAt = $post->published_at?->timezone(config('app.timezone'))->format('Y-m-d\TH:i') ?? '';
        unset($this->post);

        // A brand-new post moves to its own address, so a reload keeps editing it
        if (! request()->routeIs('admin.blog.edit')) {
            $this->redirect(route('admin.blog.edit', $post), navigate: true);
        }

        return $post;
    }

    #[Computed]
    public function preview(): string
    {
        return app(BlogPostService::class)->renderBody($this->body);
    }

    /**
     * Notes on codes in the body that will not show on the blog (unknown, inactive, or not for sale).
     *
     * @return list<string>
     */
    #[Computed]
    public function embedProblems(): array
    {
        return app(BlogEmbeds::class)->problems($this->body);
    }

    /**
     * What "Add to post" finds: approved products by title, UPID, brand or seller; or active categories or
     * verticals by name. Each with the code to insert.
     *
     * @return list<array{code: string, title: string, detail: string, image: ?string, for_sale: bool}>
     */
    #[Computed]
    public function pickerResults(): array
    {
        $term = trim($this->pickerSearch);
        if (mb_strlen($term) < 2) {
            return [];
        }
        $like = '%'.$term.'%';

        if ($this->pickerType === 'category' || $this->pickerType === 'vertical') {
            $model = $this->pickerType === 'category' ? Category::class : Vertical::class;

            return $model::where('is_active', true)
                ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('slug', 'like', $like))
                ->orderBy('name')
                ->limit(10)
                ->get()
                ->map(fn ($row) => [
                    'code' => "[[{$this->pickerType}:{$row->slug}]]",
                    'title' => $row->name,
                    'detail' => $this->pickerType === 'vertical' && method_exists($row, 'breadcrumbString') ? $row->breadcrumbString() : $row->slug,
                    'image' => null,
                    'for_sale' => true,
                ])
                ->all();
        }

        return Product::where('qc_status', ProductQcStatus::Approved)
            ->where(fn ($q) => $q->where('title', 'like', $like)
                ->orWhereHas('variants', fn ($v) => $v->where('upid', 'like', $like))
                ->orWhereHas('brand', fn ($b) => $b->where('name', 'like', $like))
                ->orWhereHas('buyBoxListing.sellerProfile', fn ($sp) => $sp->where('store_name', 'like', $like)))
            ->with([
                'images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderByDesc('is_primary')->orderBy('sort_order'),
                'buyBoxListing.variant',
                'buyBoxListing.sellerProfile',
                'variants' => fn ($q) => $q->orderBy('id'),
            ])
            ->orderByRaw('buy_box_listing_id is null')
            ->orderBy('title')
            ->limit(10)
            ->get()
            ->map(function (Product $product) {
                $listing = $product->buyBoxListing;
                $upid = $listing?->variant?->upid ?? $product->variants->first()?->upid;

                return $upid ? [
                    'code' => "[[product:{$upid}]]",
                    'title' => $product->title,
                    'detail' => $listing
                        ? '₹'.number_format($listing->sellingPriceInRupees(), 2).' · '.($listing->sellerProfile?->store_name ?? '')
                        : 'Not for sale right now',
                    'image' => $product->images->first()?->url(320),
                    'for_sale' => $listing !== null,
                ] : null;
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function tagSuggestions(): array
    {
        return BlogTag::orderBy('name')->limit(200)->pluck('name')->all();
    }

    #[Computed]
    public function coverUrl(): ?string
    {
        // Only file types Livewire may preview (not SVG, which can carry scripts)
        if ($this->coverUpload && $this->coverUpload->isPreviewable()) {
            return $this->coverUpload->temporaryUrl();
        }

        return $this->coverMediaId ? \App\Content\Models\ContentMedia::find($this->coverMediaId)?->url() : null;
    }
}; ?>

<div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <a href="{{ route('admin.blog.index') }}" wire:navigate class="text-xs font-medium text-zinc-500 hover:text-zinc-900 dark:hover:text-white">← All posts</a>
            <h1 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">{{ $this->post ? 'Edit post' : 'New post' }}</h1>
            @if ($this->post)
                <p class="mt-1 text-xs text-zinc-500">
                    {{ $this->post->statusLabel() }}@if ($this->post->published_at) &middot; @datetime($this->post->published_at)@endif
                    @if ($this->post->isVisible())
                        &middot; <a href="{{ $this->post->url() }}" target="_blank" class="font-semibold underline">View on the blog</a>
                    @endif
                </p>
            @endif
        </div>
    </div>

    @if (session('editor_status'))
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-300" data-test="editor-status">{{ session('editor_status') }}</div>
    @endif

    <div class="grid gap-6 lg:grid-cols-3">
        <!-- Main column -->
        <div class="space-y-5 lg:col-span-2">
            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-4">
                <div>
                    <label for="post-title" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Title *</label>
                    <input wire:model.live.debounce.500ms="title" id="post-title" type="text" maxlength="160"
                           class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-base font-semibold text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                    @error('title') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="post-slug" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Address</label>
                    <div class="mt-1 flex items-center rounded-lg border border-zinc-300 bg-zinc-50 text-xs dark:border-zinc-700 dark:bg-zinc-800">
                        <span class="pl-3 text-zinc-500">/blog/</span>
                        <input wire:model.blur="slug" id="post-slug" type="text" maxlength="180"
                               class="block w-full rounded-r-lg border-0 bg-transparent px-1 py-2 font-mono text-xs text-zinc-900 focus:ring-0 dark:text-white" />
                    </div>
                    @if ($this->post?->published_at)
                        <p class="mt-1 text-[11px] text-amber-700 dark:text-amber-400">Changing the address of a published post breaks links to it.</p>
                    @endif
                    @error('slug') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="post-excerpt" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Summary <span class="font-normal text-zinc-400">(shown on cards and in search results)</span></label>
                    <textarea wire:model="excerpt" id="post-excerpt" rows="2" maxlength="300"
                              class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"></textarea>
                    @error('excerpt') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
            </div>

            <!-- Body: markdown with a toolbar, and a preview -->
            <div class="rounded-xl border border-zinc-200 bg-white shadow-xs dark:border-zinc-800 dark:bg-zinc-900"
                 x-data="{
                    wrap(before, after = before, placeholder = 'text') {
                        const el = this.$refs.body;
                        const start = el.selectionStart, end = el.selectionEnd;
                        const picked = el.value.slice(start, end) || placeholder;
                        el.setRangeText(before + picked + after, start, end, 'end');
                        el.dispatchEvent(new Event('input'));
                        el.focus();
                    },
                    line(prefix) {
                        const el = this.$refs.body;
                        const start = el.value.lastIndexOf('\n', el.selectionStart - 1) + 1;
                        el.setRangeText(prefix, start, start, 'end');
                        el.dispatchEvent(new Event('input'));
                        el.focus();
                    },
                    // A product code goes on its own line, so it shows as a card; a category or vertical goes in the text as a link.
                    // A product straight after another product joins its row of cards.
                    insertCode(code) {
                        const el = this.$refs.body;
                        const block = code.startsWith('[[product:');
                        let at = el.selectionStart ?? el.value.length;
                        const end = el.selectionEnd ?? at;
                        const before = el.value.slice(0, at);
                        let text = code;
                        if (block && /\[\[product:[^\]\s]+\]\]\n\n$/.test(before)) {
                            at -= 1;
                            text = code + '\n\n';
                        } else if (block) {
                            text = (before === '' || before.endsWith('\n\n') ? '' : (before.endsWith('\n') ? '\n' : '\n\n')) + code + '\n\n';
                        }
                        el.setRangeText(text, at, end, 'end');
                        el.dispatchEvent(new Event('input'));
                    },
                 }"
                 x-on:blog-insert-code.window="insertCode($event.detail.code)">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-zinc-100 px-3 py-2 dark:border-zinc-800">
                    <div class="flex flex-wrap gap-1 text-xs font-semibold text-zinc-700 dark:text-zinc-300 {{ $tab !== 'write' ? 'invisible' : '' }}">
                        <button type="button" x-on:click="line('## ')" class="rounded px-2 py-1 hover:bg-zinc-100 dark:hover:bg-zinc-800" title="Heading">H2</button>
                        <button type="button" x-on:click="line('### ')" class="rounded px-2 py-1 hover:bg-zinc-100 dark:hover:bg-zinc-800" title="Smaller heading">H3</button>
                        <button type="button" x-on:click="wrap('**')" class="rounded px-2 py-1 font-bold hover:bg-zinc-100 dark:hover:bg-zinc-800" title="Bold">B</button>
                        <button type="button" x-on:click="wrap('*')" class="rounded px-2 py-1 italic hover:bg-zinc-100 dark:hover:bg-zinc-800" title="Italic">I</button>
                        <button type="button" x-on:click="wrap('[', '](https://)', 'link text')" class="rounded px-2 py-1 hover:bg-zinc-100 dark:hover:bg-zinc-800" title="Link">Link</button>
                        <button type="button" x-on:click="line('- ')" class="rounded px-2 py-1 hover:bg-zinc-100 dark:hover:bg-zinc-800" title="Bullet list">• List</button>
                        <button type="button" x-on:click="line('1. ')" class="rounded px-2 py-1 hover:bg-zinc-100 dark:hover:bg-zinc-800" title="Numbered list">1. List</button>
                        <button type="button" x-on:click="line('> ')" class="rounded px-2 py-1 hover:bg-zinc-100 dark:hover:bg-zinc-800" title="Quote">Quote</button>
                    </div>
                    <div class="flex gap-1 text-xs font-semibold">
                        <button type="button" wire:click="$set('tab', 'write')" class="rounded-lg px-3 py-1 {{ $tab === 'write' ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'text-zinc-600 dark:text-zinc-400' }}">Write</button>
                        <button type="button" wire:click="$set('tab', 'preview')" data-test="preview-tab" class="rounded-lg px-3 py-1 {{ $tab === 'preview' ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'text-zinc-600 dark:text-zinc-400' }}">Preview</button>
                    </div>
                </div>
                <div @class(['hidden' => $tab !== 'write'])>
                    <label for="post-body" class="sr-only">Body</label>
                    <textarea x-ref="body" wire:model="body" id="post-body" rows="22"
                              placeholder="Write in markdown. Start sections with ## Heading."
                              class="block w-full resize-y border-0 bg-transparent px-4 py-3 font-mono text-sm text-zinc-900 focus:ring-0 dark:text-white"></textarea>
                </div>
                @if ($tab === 'preview')
                    <div class="blog-body px-5 py-4" data-test="body-preview">
                        {!! $this->preview !!}
                    </div>
                @endif
                @error('body') <p class="px-4 pb-3 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>

            @if ($this->embedProblems !== [])
                <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-xs text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-amber-200" data-test="embed-problems">
                    <p class="font-bold">Some codes will not show on the blog:</p>
                    <ul class="mt-1 list-disc space-y-0.5 pl-5">
                        @foreach ($this->embedProblems as $problem)
                            <li class="font-mono">{{ $problem }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>

        <!-- Side column -->
        <div class="space-y-5">
            <!-- Add a product, category or vertical -->
            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-3" data-test="embed-picker">
                <div>
                    <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Add to post</h2>
                    <p class="text-[11px] text-zinc-500">A product shows as a live card with its current price. Categories and verticals become links.</p>
                </div>
                <div class="flex gap-1 text-xs font-semibold">
                    @foreach (['product' => 'Product', 'category' => 'Category', 'vertical' => 'Vertical'] as $key => $label)
                        <button type="button" wire:click="$set('pickerType', '{{ $key }}')" class="rounded-lg px-2.5 py-1 {{ $pickerType === $key ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800' }}">{{ $label }}</button>
                    @endforeach
                </div>
                <input wire:model.live.debounce.300ms="pickerSearch" type="search" aria-label="Search to add"
                       placeholder="{{ $pickerType === 'product' ? 'Title, UPID, brand or seller' : 'Name' }}"
                       class="block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                @if (mb_strlen(trim($pickerSearch)) >= 2)
                    <ul class="max-h-80 divide-y divide-zinc-100 overflow-y-auto dark:divide-zinc-800" data-test="picker-results">
                        @forelse ($this->pickerResults as $result)
                            <li class="flex items-center gap-2 py-2" wire:key="pick-{{ $result['code'] }}">
                                @if ($pickerType === 'product')
                                    @if ($result['image'])
                                        <img src="{{ $result['image'] }}" alt="" class="size-10 shrink-0 rounded-md object-cover" />
                                    @else
                                        <span class="size-10 shrink-0 rounded-md bg-zinc-100 dark:bg-zinc-800"></span>
                                    @endif
                                @endif
                                <div class="min-w-0 flex-1">
                                    <div class="truncate text-xs font-semibold text-zinc-900 dark:text-white">{{ $result['title'] }}</div>
                                    <div class="truncate text-[11px] {{ $result['for_sale'] ? 'text-zinc-500' : 'text-amber-700 dark:text-amber-400' }}">{{ $result['detail'] }}</div>
                                </div>
                                <button type="button" x-on:click="$dispatch('blog-insert-code', { code: @js($result['code']) }); $wire.$set('tab', 'write')"
                                        class="shrink-0 rounded-md border border-zinc-300 px-2 py-1 text-[11px] font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">Insert</button>
                            </li>
                        @empty
                            <li class="py-3 text-center text-xs text-zinc-500">Nothing found.</li>
                        @endforelse
                    </ul>
                @endif
            </div>

            <!-- Publish -->
            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-3">
                <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Publish</h2>
                @php $isPublished = $this->post?->status === \App\Blog\Enums\BlogPostStatus::Published; @endphp

                @if (! $isPublished || auth('admin')->user()?->can('blog.publish'))
                    <button type="button" wire:click="save" data-test="save-btn" class="w-full rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">
                        {{ $isPublished ? 'Save changes (live)' : 'Save draft' }}
                    </button>
                @else
                    <p class="text-xs text-zinc-500">This post is live. Only staff who can publish may change it.</p>
                @endif

                @can('blog.publish')
                    @unless ($this->post?->isVisible())
                        <button type="button" wire:click="publishNow" wire:confirm="Publish this post on the blog now?" data-test="publish-btn" class="w-full rounded-lg bg-emerald-600 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-700">Publish now</button>
                    @endunless
                    <div class="border-t border-zinc-100 pt-3 dark:border-zinc-800">
                        <label for="publish-at" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Or schedule for</label>
                        <div class="mt-1 flex gap-2">
                            <input wire:model="publishAt" id="publish-at" type="datetime-local" class="min-w-0 flex-1 rounded-lg border border-zinc-300 bg-white px-2 py-1.5 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                            <button type="button" wire:click="schedule" data-test="schedule-btn" class="rounded-lg border border-sky-300 px-3 py-1.5 text-xs font-semibold text-sky-800 hover:bg-sky-50 dark:border-sky-800 dark:text-sky-300 dark:hover:bg-sky-950">Schedule</button>
                        </div>
                        @error('publishAt') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    @if ($isPublished)
                        <button type="button" wire:click="unpublish" wire:confirm="Take this post off the blog? It becomes a draft." data-test="unpublish-btn" class="w-full rounded-lg border border-amber-300 px-4 py-2 text-xs font-semibold text-amber-800 hover:bg-amber-50 dark:border-amber-800 dark:text-amber-300 dark:hover:bg-amber-950">Unpublish</button>
                    @endif
                    @if ($this->post)
                        <button type="button" wire:click="delete" wire:confirm="Delete this post for good? This cannot be undone." data-test="delete-btn" class="w-full text-center text-xs font-semibold text-red-600 hover:underline dark:text-red-400">Delete post</button>
                    @endif
                @else
                    <p class="text-[11px] text-zinc-500">Someone with publish rights puts posts live.</p>
                @endcan
            </div>

            <!-- Tags -->
            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-2">
                <label for="post-tags" class="block text-sm font-bold text-zinc-900 dark:text-white">Tags</label>
                <input wire:model="tagsInput" id="post-tags" type="text" list="blog-tag-list" placeholder="e.g. Gift ideas, Wooden toys"
                       class="block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                <datalist id="blog-tag-list">
                    @foreach ($this->tagSuggestions as $tagName)
                        <option value="{{ $tagName }}"></option>
                    @endforeach
                </datalist>
                <p class="text-[11px] text-zinc-500">Separate tags with commas. New tags are created when you save.</p>
                @error('tagsInput') <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>

            <!-- Cover -->
            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-2">
                <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Cover image</h2>
                @if ($this->coverUrl)
                    <img src="{{ $this->coverUrl }}" alt="" class="aspect-[1200/630] w-full rounded-lg object-cover" />
                    <button type="button" wire:click="removeCover" class="text-xs font-semibold text-red-600 hover:underline dark:text-red-400">Remove cover</button>
                @endif
                <input wire:model="coverUpload" type="file" accept="image/png,image/jpeg,image/webp" aria-label="Cover image"
                       class="block w-full text-xs text-zinc-500 file:mr-3 file:rounded-md file:border-0 file:bg-zinc-100 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-zinc-700 dark:file:bg-zinc-800 dark:file:text-zinc-300" />
                @error('coverUpload') <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                <input wire:model="coverAlt" type="text" maxlength="255" placeholder="Describe the image" aria-label="Cover image description"
                       class="block w-full rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                @error('coverAlt') <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                <p class="text-[11px] text-zinc-500">Best at 1200 × 630. Also used when the post is shared.</p>
            </div>

            <!-- SEO -->
            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 space-y-3">
                <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Search results</h2>
                <div>
                    <label for="seo-title" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Meta title <span class="font-normal text-zinc-400">({{ mb_strlen($seoTitle) }}/70)</span></label>
                    <input wire:model.live.debounce.400ms="seoTitle" id="seo-title" type="text" maxlength="70" placeholder="{{ $title ?: 'Blank uses the post title' }}"
                           class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                    @error('seoTitle') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="seo-description" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Meta description <span class="font-normal text-zinc-400">({{ mb_strlen($seoDescription) }}/160)</span></label>
                    <textarea wire:model.live.debounce.400ms="seoDescription" id="seo-description" rows="3" maxlength="160" placeholder="Blank uses the summary"
                              class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"></textarea>
                    @error('seoDescription') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <label class="flex items-center gap-2 text-xs text-zinc-700 dark:text-zinc-300">
                    <input wire:model="noindex" type="checkbox" class="rounded border-zinc-300 dark:border-zinc-700 dark:bg-zinc-800" />
                    Hide from search engines
                </label>
            </div>
        </div>
    </div>
</div>
