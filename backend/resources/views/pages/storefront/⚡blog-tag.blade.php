<?php

use App\Blog\Models\BlogPost;
use App\Blog\Models\BlogTag;
use App\SEO\Schema\BreadcrumbSchema;
use App\SEO\SeoData;
use App\SEO\Services\SeoResolver;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.storefront')] class extends Component {
    use WithPagination;

    public string $slug = '';

    public function mount(string $slug): void
    {
        $this->slug = $slug;

        // A tag with no published posts has nothing to show
        if (! $this->tag || $this->posts->total() === 0) {
            abort(404);
        }
    }

    #[Computed]
    public function tag(): ?BlogTag
    {
        return BlogTag::where('slug', $this->slug)->first();
    }

    /**
     * @return LengthAwarePaginator<int, BlogPost>
     */
    #[Computed]
    public function posts(): LengthAwarePaginator
    {
        return BlogPost::visible()
            ->with(['cover', 'tags'])
            ->whereHas('tags', fn ($q) => $q->where('blog_tags.id', $this->tag?->id))
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate(12);
    }

    public function seo(): SeoData
    {
        $tag = $this->tag;
        $page = max(1, (int) request()->query('page', 1));

        return SeoData::make(
            title: $page > 1 ? "{$tag->name} - Page {$page}" : $tag->name,
            description: $tag->description ?: "Posts about {$tag->name} on the ".brand_name().' blog.',
            canonical: $page > 1 ? route('blog.tag', ['slug' => $tag->slug, 'page' => $page]) : $tag->url(),
            // Thin tag pages stay out of search results until they have enough posts
            robots: $this->posts->total() < BlogTag::MIN_INDEXABLE_POSTS ? SeoResolver::NOINDEX_ROBOTS : null,
            schema: [BreadcrumbSchema::build([
                ['name' => 'Home', 'url' => route('home')],
                ['name' => 'Blog', 'url' => route('blog.index')],
                ['name' => $tag->name, 'url' => $tag->url()],
            ])],
        );
    }
}; ?>

<div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
    <nav class="mb-4 text-xs text-zinc-500 dark:text-zinc-400" aria-label="Breadcrumb">
        <a href="{{ route('home') }}" wire:navigate class="hover:text-zinc-800 dark:hover:text-zinc-200">Home</a>
        <span>/</span>
        <a href="{{ route('blog.index') }}" wire:navigate class="hover:text-zinc-800 dark:hover:text-zinc-200">Blog</a>
        <span>/</span>
        <span class="font-medium text-zinc-800 dark:text-zinc-200">{{ $this->tag->name }}</span>
    </nav>

    <header class="mb-8">
        <h1 class="text-3xl font-black tracking-tight text-zinc-900 sm:text-4xl dark:text-white">{{ $this->tag->name }}</h1>
        @if ($this->tag->description)
            <p class="mt-2 max-w-2xl text-sm text-zinc-600 dark:text-zinc-400">{{ $this->tag->description }}</p>
        @endif
    </header>

    <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($this->posts as $post)
            <x-blog.post-card :post="$post" wire:key="tag-post-{{ $post->id }}" />
        @endforeach
    </div>

    <div class="mt-8">{{ $this->posts->links() }}</div>
</div>
