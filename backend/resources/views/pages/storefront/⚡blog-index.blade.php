<?php

use App\Blog\Models\BlogPost;
use App\SEO\Schema\BreadcrumbSchema;
use App\SEO\SeoData;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.storefront')] class extends Component {
    use WithPagination;

    /**
     * @return LengthAwarePaginator<int, BlogPost>
     */
    #[Computed]
    public function posts(): LengthAwarePaginator
    {
        return BlogPost::visible()
            ->with(['cover', 'tags'])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate(12);
    }

    public function seo(): SeoData
    {
        $page = max(1, (int) request()->query('page', 1));
        $canonical = $page > 1 ? route('blog.index', ['page' => $page]) : route('blog.index');

        return SeoData::make(
            title: $page > 1 ? "Blog - Page {$page}" : 'Blog: gift ideas and toy guides',
            description: 'Gift ideas, buying guides and play ideas for kids, from the '.brand_name().' team.',
            canonical: $canonical,
            schema: [BreadcrumbSchema::build([
                ['name' => 'Home', 'url' => route('home')],
                ['name' => 'Blog', 'url' => route('blog.index')],
            ])],
        );
    }
}; ?>

<div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
    <nav class="mb-4 text-xs text-zinc-500 dark:text-zinc-400" aria-label="Breadcrumb">
        <a href="{{ route('home') }}" wire:navigate class="hover:text-zinc-800 dark:hover:text-zinc-200">Home</a> <span>/</span> <span class="font-medium text-zinc-800 dark:text-zinc-200">Blog</span>
    </nav>

    <header class="mb-8">
        <h1 class="text-3xl font-black tracking-tight text-zinc-900 sm:text-4xl dark:text-white">Blog</h1>
        <p class="mt-2 max-w-2xl text-sm text-zinc-600 dark:text-zinc-400">Gift ideas, buying guides and play ideas for kids.</p>
    </header>

    @if ($this->posts->isEmpty())
        <p class="rounded-2xl border border-dashed border-zinc-300 p-12 text-center text-sm text-zinc-500 dark:border-zinc-700">New posts are on their way. Meanwhile, <a href="{{ route('products.index') }}" wire:navigate class="font-semibold underline">browse the shop</a>.</p>
    @else
        <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($this->posts as $post)
                <x-blog.post-card :post="$post" wire:key="blog-{{ $post->id }}" />
            @endforeach
        </div>

        <div class="mt-8">{{ $this->posts->links() }}</div>
    @endif
</div>
