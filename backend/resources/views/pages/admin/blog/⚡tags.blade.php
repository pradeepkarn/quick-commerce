<?php

use App\Blog\Models\BlogPost;
use App\Blog\Models\BlogTag;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin')] #[Title('Blog tags')] class extends Component {
    public ?int $editingId = null;
    public bool $showForm = false;
    public string $name = '';
    public string $slug = '';
    public string $description = '';

    /**
     * Tags with how many posts use them and how many of those are live.
     *
     * @return Collection<int, BlogTag>
     */
    #[Computed]
    public function tags(): Collection
    {
        return BlogTag::withCount([
            'posts',
            'posts as visible_posts_count' => fn ($q) => $q->visible(),
        ])->orderBy('name')->get();
    }

    public function create(): void
    {
        $this->authorize(AdminPermissions::BLOG_MANAGE);
        $this->reset(['editingId', 'name', 'slug', 'description']);
        $this->resetErrorBag();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $this->authorize(AdminPermissions::BLOG_MANAGE);
        $tag = BlogTag::findOrFail($id);
        $this->editingId = $tag->id;
        $this->name = $tag->name;
        $this->slug = $tag->slug;
        $this->description = (string) $tag->description;
        $this->resetErrorBag();
        $this->showForm = true;
    }

    public function save(): void
    {
        $this->authorize(AdminPermissions::BLOG_MANAGE);

        $this->slug = Str::slug(trim($this->slug) !== '' ? $this->slug : $this->name);
        $this->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'slug' => ['required', 'string', 'max:70', Rule::unique('blog_tags', 'slug')->ignore($this->editingId)],
            'description' => ['nullable', 'string', 'max:300'],
        ]);

        $data = ['name' => trim($this->name), 'slug' => $this->slug, 'description' => trim($this->description) ?: null];
        $tag = $this->editingId ? tap(BlogTag::findOrFail($this->editingId))->update($data) : BlogTag::create($data);

        AdminActivityLogger::log('blog.tag_saved', $tag, ['name' => $tag->name]);
        $this->showForm = false;
        unset($this->tags);
        session()->flash('status', "Tag [{$tag->name}] saved.");
    }

    public function delete(int $id): void
    {
        $this->authorize(AdminPermissions::BLOG_MANAGE);
        $tag = BlogTag::findOrFail($id);

        AdminActivityLogger::log('blog.tag_deleted', $tag, ['name' => $tag->name]);
        $tag->delete();
        unset($this->tags);
        session()->flash('status', "Tag [{$tag->name}] deleted. Posts keep their other tags.");
    }
}; ?>

<div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <a href="{{ route('admin.blog.index') }}" wire:navigate class="text-xs font-medium text-zinc-500 hover:text-zinc-900 dark:hover:text-white">← All posts</a>
            <h1 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Blog tags</h1>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">A tag page appears in search engines once it has {{ BlogTag::MIN_INDEXABLE_POSTS }} published posts.</p>
        </div>
        @can('blog.manage')
            <button type="button" wire:click="create" data-test="new-tag-btn" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900">New tag</button>
        @endcan
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-300">{{ session('status') }}</div>
    @endif

    @if ($showForm)
        <form wire:submit="save" class="space-y-3 rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label for="tag-name" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Name *</label>
                    <input wire:model="name" id="tag-name" type="text" maxlength="60" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                    @error('name') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="tag-slug" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Address <span class="font-normal text-zinc-400">(blank makes one from the name)</span></label>
                    <input wire:model="slug" id="tag-slug" type="text" maxlength="70" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 font-mono text-xs text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                    @error('slug') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
            </div>
            <div>
                <label for="tag-description" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Description <span class="font-normal text-zinc-400">(shown on the tag page and in search results)</span></label>
                <textarea wire:model="description" id="tag-description" rows="2" maxlength="300" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"></textarea>
                @error('description') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>
            <div class="flex gap-2">
                <button type="submit" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-semibold text-white dark:bg-white dark:text-zinc-900">Save tag</button>
                <button type="button" wire:click="$set('showForm', false)" class="rounded-lg border border-zinc-300 px-4 py-2 text-xs font-semibold text-zinc-700 dark:border-zinc-700 dark:text-zinc-300">Cancel</button>
            </div>
        </form>
    @endif

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <table class="w-full text-left text-sm text-zinc-600 dark:text-zinc-400">
            <thead class="border-b border-zinc-200 bg-zinc-50 text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:border-zinc-800 dark:bg-zinc-800/50 dark:text-zinc-400">
                <tr>
                    <th class="px-4 py-3">Tag</th>
                    <th class="px-4 py-3">Posts</th>
                    <th class="px-4 py-3">In search engines</th>
                    <th class="px-4 py-3 text-right">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->tags as $tag)
                    <tr wire:key="tag-{{ $tag->id }}">
                        <td class="px-4 py-3">
                            <div class="font-semibold text-zinc-900 dark:text-white">{{ $tag->name }}</div>
                            <div class="font-mono text-[11px] text-zinc-400">/blog/tag/{{ $tag->slug }}</div>
                        </td>
                        <td class="px-4 py-3 text-xs">{{ $tag->visible_posts_count }} published &middot; {{ $tag->posts_count }} in all</td>
                        <td class="px-4 py-3 text-xs">{{ $tag->visible_posts_count >= BlogTag::MIN_INDEXABLE_POSTS ? 'Yes' : 'Not yet' }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            @if ($tag->visible_posts_count > 0)
                                <a href="{{ $tag->url() }}" target="_blank" class="mr-2 text-xs font-semibold text-zinc-600 hover:underline dark:text-zinc-300">View</a>
                            @endif
                            @can('blog.manage')
                                <button type="button" wire:click="edit({{ $tag->id }})" class="mr-2 text-xs font-semibold text-zinc-700 hover:underline dark:text-zinc-200">Edit</button>
                                <button type="button" wire:click="delete({{ $tag->id }})" wire:confirm="Delete the tag [{{ $tag->name }}]? It is removed from {{ $tag->posts_count }} posts." class="text-xs font-semibold text-red-600 hover:underline dark:text-red-400">Delete</button>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-12 text-center text-sm text-zinc-500">No tags yet. Add them while writing a post, or here.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
