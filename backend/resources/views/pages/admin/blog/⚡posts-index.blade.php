<?php

use App\Blog\Enums\BlogPostStatus;
use App\Blog\Models\BlogPost;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.admin')] #[Title('Blog')] class extends Component {
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $status = 'all';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, BlogPost>
     */
    #[Computed]
    public function posts(): LengthAwarePaginator
    {
        return BlogPost::with(['tags', 'author', 'cover'])
            ->when($this->search !== '', fn ($q) => $q->where(fn ($s) => $s->where('title', 'like', '%'.trim($this->search).'%')->orWhere('slug', 'like', '%'.trim($this->search).'%')))
            ->when($this->status === 'draft', fn ($q) => $q->where('status', BlogPostStatus::Draft))
            ->when($this->status === 'scheduled', fn ($q) => $q->where('status', BlogPostStatus::Published)->where('published_at', '>', now()))
            ->when($this->status === 'published', fn ($q) => $q->visible())
            ->orderByRaw('published_at is null desc')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate(20);
    }

    /**
     * @return array{all: int, draft: int, scheduled: int, published: int}
     */
    #[Computed]
    public function counts(): array
    {
        return [
            'all' => BlogPost::count(),
            'draft' => BlogPost::where('status', BlogPostStatus::Draft)->count(),
            'scheduled' => BlogPost::where('status', BlogPostStatus::Published)->where('published_at', '>', now())->count(),
            'published' => BlogPost::visible()->count(),
        ];
    }
}; ?>

<div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Blog</h1>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Posts that bring readers from search and send them to products.</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('admin.blog.tags') }}" wire:navigate class="rounded-lg border border-zinc-300 px-3 py-2 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800">Tags</a>
            @if (auth('admin')->user()?->can('blog.ai') && auth('admin')->user()?->can('blog.manage'))
                <a href="{{ route('admin.blog.ai') }}" wire:navigate data-test="ai-draft-link" class="rounded-lg border border-violet-300 px-3 py-2 text-xs font-semibold text-violet-800 hover:bg-violet-50 dark:border-violet-800 dark:text-violet-300 dark:hover:bg-violet-950">Write with AI</a>
            @endif
            @can('blog.manage')
                <a href="{{ route('admin.blog.create') }}" wire:navigate data-test="new-post-btn" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900">New post</a>
            @endcan
        </div>
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-300">{{ session('status') }}</div>
    @endif

    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="flex flex-wrap gap-1 text-xs font-medium">
            @foreach (['all' => 'All', 'draft' => 'Drafts', 'scheduled' => 'Scheduled', 'published' => 'Published'] as $key => $label)
                <button type="button" wire:click="$set('status', '{{ $key }}')"
                        class="rounded-lg px-3 py-1.5 transition {{ $status === $key ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900 font-bold' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800' }}">
                    {{ $label }} <span class="opacity-70">{{ $this->counts[$key] }}</span>
                </button>
            @endforeach
        </div>
        <input wire:model.live.debounce.300ms="search" type="search" placeholder="Search posts..." aria-label="Search posts"
               class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 sm:w-72 dark:border-zinc-700 dark:bg-zinc-900 dark:text-white" />
    </div>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <table class="w-full text-left text-sm text-zinc-600 dark:text-zinc-400">
            <thead class="border-b border-zinc-200 bg-zinc-50 text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:border-zinc-800 dark:bg-zinc-800/50 dark:text-zinc-400">
                <tr>
                    <th class="px-4 py-3">Post</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3">Tags</th>
                    <th class="px-4 py-3">Author</th>
                    <th class="px-4 py-3 text-right">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->posts as $post)
                    <tr wire:key="post-{{ $post->id }}" data-test="post-row">
                        <td class="px-4 py-3">
                            <div class="flex items-center gap-3">
                                @if ($post->cover)
                                    <img src="{{ $post->cover->url() }}" alt="" class="size-10 shrink-0 rounded-md object-cover" />
                                @else
                                    <span class="size-10 shrink-0 rounded-md bg-zinc-100 dark:bg-zinc-800"></span>
                                @endif
                                <div class="min-w-0">
                                    <div class="truncate font-semibold text-zinc-900 dark:text-white">{{ $post->title }}</div>
                                    <div class="truncate font-mono text-[11px] text-zinc-400">/blog/{{ $post->slug }}</div>
                                </div>
                            </div>
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">
                            @php $label = $post->statusLabel(); @endphp
                            <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ match ($label) { 'Published' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300', 'Scheduled' => 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300', default => 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300' } }}">{{ $label }}</span>
                            @if ($post->published_at)
                                <div class="mt-1 text-[11px] text-zinc-400">@datetime($post->published_at)</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-xs">{{ $post->tags->pluck('name')->implode(', ') ?: '—' }}</td>
                        <td class="px-4 py-3 text-xs">{{ $post->author?->name ?? '—' }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            @if ($post->isVisible())
                                <a href="{{ $post->url() }}" target="_blank" class="mr-2 text-xs font-semibold text-zinc-600 hover:underline dark:text-zinc-300">View</a>
                            @endif
                            @can('blog.manage')
                                <a href="{{ route('admin.blog.edit', $post) }}" wire:navigate class="rounded-lg border border-zinc-200 px-3 py-1.5 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">Edit</a>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-4 py-12 text-center text-sm text-zinc-500">No posts yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->posts->links() }}
</div>
