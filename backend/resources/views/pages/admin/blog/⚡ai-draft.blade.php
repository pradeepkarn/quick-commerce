<?php

use App\Ai\AiAccess;
use App\Ai\Jobs\WriteBlogDraftJob;
use App\Ai\Support\AiBackground;
use App\Ai\Support\AiJobResult;
use App\Blog\Models\BlogPost;
use App\Blog\Services\BlogDraftWriter;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\Vertical;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin')] #[Title('Write a draft with AI')] class extends Component {
    public string $subject = 'vertical';
    public string $search = '';
    public ?int $subjectId = null;
    public string $subjectName = '';
    public string $length = 'standard';
    public string $notes = '';

    // Writing in the background: the outcome's token, and when it started (unix seconds)
    public ?string $jobToken = null;
    public ?int $jobStartedAt = null;

    public function updatedSubject(): void
    {
        $this->reset(['search', 'subjectId', 'subjectName']);
        $this->resetErrorBag();
    }

    public function choose(int $id, string $name): void
    {
        $this->subjectId = $id;
        $this->subjectName = $name;
        $this->search = '';
    }

    #[Computed]
    public function refusal(): ?string
    {
        return app(AiAccess::class)->staffRefusal(Auth::guard('admin')->user());
    }

    #[Computed]
    public function remaining(): int
    {
        return app(AiAccess::class)->staffRemainingToday(Auth::guard('admin')->user());
    }

    /**
     * Products on sale; or active verticals and categories with how many products on sale they have.
     *
     * @return list<array{id: int, name: string, detail: string, image: ?string}>
     */
    #[Computed]
    public function results(): array
    {
        $term = trim($this->search);
        if (mb_strlen($term) < 2) {
            return [];
        }
        $like = '%'.$term.'%';
        $listed = fn ($q) => $q->where('qc_status', ProductQcStatus::Approved)->whereNotNull('buy_box_listing_id');

        return match ($this->subject) {
            'product' => Product::where($listed)
                ->where(fn ($q) => $q->where('title', 'like', $like)->orWhereHas('variants', fn ($v) => $v->where('upid', 'like', $like)))
                ->with(['images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderByDesc('is_primary')->orderBy('sort_order'), 'vertical'])
                ->orderBy('title')->limit(10)->get()
                ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->title, 'detail' => (string) $p->vertical?->name, 'image' => $p->images->first()?->url(320)])
                ->all(),
            'vertical' => Vertical::where('is_active', true)->where('name', 'like', $like)
                ->withCount(['products as listed_count' => $listed])
                ->orderBy('name')->limit(10)->get()
                ->map(fn (Vertical $v) => ['id' => $v->id, 'name' => $v->name, 'detail' => $v->breadcrumbString().' · '.$v->listed_count.' on sale', 'image' => null])
                ->all(),
            default => Category::where('is_active', true)->where('name', 'like', $like)
                ->orderBy('name')->limit(10)->get()
                ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->name, 'detail' => $c->breadcrumbString(), 'image' => null])
                ->all(),
        };
    }

    public function write(): void
    {
        $this->authorize(AdminPermissions::BLOG_AI);
        $this->authorize(AdminPermissions::BLOG_MANAGE);
        $this->resetErrorBag();

        $this->validate([
            'subject' => ['required', 'in:'.implode(',', BlogDraftWriter::SUBJECTS)],
            'subjectId' => ['required', 'integer'],
            'length' => ['required', 'in:'.implode(',', array_keys(BlogDraftWriter::LENGTHS))],
            'notes' => ['nullable', 'string', 'max:300'],
        ], ['subjectId.required' => 'Search and pick what the post is about.']);

        // Already writing: one draft at a time
        if ($this->jobToken !== null) {
            return;
        }

        $admin = Auth::guard('admin')->user();
        if ($reason = app(AiAccess::class)->staffRefusal($admin)) {
            $this->addError('ai', $reason);

            return;
        }

        $token = (string) Str::uuid();
        AiJobResult::start($token);
        $this->jobToken = $token;
        $this->jobStartedAt = now()->getTimestamp();

        // On the server the draft is written in the background and this page checks for it (checkDraft); without
        // a queue for it (a PC, tests) it is written at once
        $job = new WriteBlogDraftJob($token, $admin->id, $this->subject, (int) $this->subjectId, $this->length, $this->notes, AiBackground::queued());
        if (AiBackground::queued()) {
            AiBackground::dispatch($job);
        } else {
            dispatch_sync($job);
        }

        $this->checkDraft();
    }

    /**
     * Polled every few seconds while AI writes: opens the draft once it is ready.
     */
    public function checkDraft(): void
    {
        if ($this->jobToken === null) {
            return;
        }

        $result = AiJobResult::get($this->jobToken);
        $status = $result['status'] ?? null;

        if ($status === null || $status === AiJobResult::PENDING) {
            if (now()->getTimestamp() - (int) $this->jobStartedAt > AiBackground::pageWaitSeconds()) {
                $this->stopJob();
                $this->addError('ai', 'AI is taking too long right now. If it finishes later, the draft appears under All posts.');
            }

            return;
        }

        $postId = (int) ($result['payload']['post_id'] ?? 0);
        $error = $result['error'] ?? null;
        $this->stopJob();

        $post = $postId ? BlogPost::find($postId) : null;
        if ($status === AiJobResult::FAILED || ! $post) {
            $this->addError('ai', $error ?: 'AI could not write this draft. Please try again.');

            return;
        }

        session()->flash('editor_status', 'AI wrote this draft from our product facts. Read every line, add what only you know, then publish when it is right.');
        $this->redirect(route('admin.blog.edit', $post), navigate: true);
    }

    protected function stopJob(): void
    {
        if ($this->jobToken !== null) {
            AiJobResult::forget($this->jobToken);
        }

        $this->jobToken = null;
        $this->jobStartedAt = null;
    }
}; ?>

<div class="mx-auto max-w-3xl space-y-6">
    <div>
        <a href="{{ route('admin.blog.index') }}" wire:navigate class="text-xs font-medium text-zinc-500 hover:text-zinc-900 dark:hover:text-white">← All posts</a>
        <h1 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Write a draft with AI</h1>
        <p class="text-sm text-zinc-500 dark:text-zinc-400">AI writes from the facts in our catalogue and links only products on sale. You get a draft to edit; nothing is published.</p>
    </div>

    @if ($this->refusal)
        <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-amber-200" data-test="ai-refusal">{{ $this->refusal }}</div>
    @endif

    <form wire:submit="write" class="space-y-5 rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <div>
            <span class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">What is the post about?</span>
            <div class="mt-2 grid gap-2 sm:grid-cols-3">
                @foreach (['product' => ['One product', 'A spotlight on one product'], 'vertical' => ['A vertical', 'A buying guide, e.g. Stacking Toys'], 'category' => ['A category', 'Gift ideas across a range']] as $key => [$label, $hint])
                    <label class="flex cursor-pointer flex-col rounded-lg border p-3 text-xs {{ $subject === $key ? 'border-violet-500 bg-violet-50 ring-1 ring-violet-500 dark:bg-violet-950/30' : 'border-zinc-200 dark:border-zinc-700' }}">
                        <span class="flex items-center gap-2 font-semibold text-zinc-900 dark:text-white">
                            <input type="radio" wire:model.live="subject" value="{{ $key }}" class="text-violet-600" /> {{ $label }}
                        </span>
                        <span class="mt-1 text-zinc-500 dark:text-zinc-400">{{ $hint }}</span>
                    </label>
                @endforeach
            </div>
        </div>

        <div>
            @if ($subjectId)
                <div class="flex items-center justify-between rounded-lg border border-violet-200 bg-violet-50 px-3 py-2 text-sm dark:border-violet-900/50 dark:bg-violet-950/30" data-test="ai-subject">
                    <span class="font-semibold text-zinc-900 dark:text-white">{{ $subjectName }}</span>
                    <button type="button" wire:click="$set('subjectId', null)" class="text-xs font-semibold text-zinc-600 hover:underline dark:text-zinc-300">Change</button>
                </div>
            @else
                <label for="ai-search" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Search {{ $subject === 'product' ? 'products on sale' : ($subject === 'vertical' ? 'verticals' : 'categories') }}</label>
                <input wire:model.live.debounce.300ms="search" id="ai-search" type="search" placeholder="{{ $subject === 'product' ? 'Title or UPID' : 'Name' }}"
                       class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                @if (mb_strlen(trim($search)) >= 2)
                    <ul class="mt-2 max-h-72 divide-y divide-zinc-100 overflow-y-auto rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700" data-test="ai-results">
                        @forelse ($this->results as $row)
                            <li wire:key="ai-pick-{{ $row['id'] }}">
                                <button type="button" wire:click="choose({{ $row['id'] }}, @js($row['name']))" class="flex w-full items-center gap-3 px-3 py-2 text-left hover:bg-zinc-50 dark:hover:bg-zinc-800">
                                    @if ($subject === 'product')
                                        @if ($row['image'])
                                            <img src="{{ $row['image'] }}" alt="" class="size-9 shrink-0 rounded-md object-cover" />
                                        @else
                                            <span class="size-9 shrink-0 rounded-md bg-zinc-100 dark:bg-zinc-800"></span>
                                        @endif
                                    @endif
                                    <span class="min-w-0">
                                        <span class="block truncate text-sm font-semibold text-zinc-900 dark:text-white">{{ $row['name'] }}</span>
                                        <span class="block truncate text-xs text-zinc-500">{{ $row['detail'] }}</span>
                                    </span>
                                </button>
                            </li>
                        @empty
                            <li class="px-3 py-3 text-center text-xs text-zinc-500">Nothing found.</li>
                        @endforelse
                    </ul>
                @endif
            @endif
            @error('subjectId') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <label for="ai-length" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Length</label>
                <select wire:model="length" id="ai-length" class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white">
                    <option value="short">Short (about 450 words)</option>
                    <option value="standard">Standard (about 800 words)</option>
                    <option value="long">Long (about 1,300 words)</option>
                </select>
            </div>
            <div class="sm:col-span-2">
                <label for="ai-notes" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Angle <span class="font-normal text-zinc-400">(optional)</span></label>
                <input wire:model="notes" id="ai-notes" type="text" maxlength="300" placeholder="e.g. return gifts for a 5th birthday party"
                       class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                @error('notes') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>
        </div>

        @error('ai') <p class="rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-950/30 dark:text-red-300" data-test="ai-error">{{ $message }}</p> @enderror

        @if ($jobToken)
            {{-- Writing in the background: the bar creeps towards 95% over a couple of minutes; the draft opens when ready --}}
            <div class="space-y-1.5 border-t border-zinc-100 pt-4 dark:border-zinc-800" wire:poll.3s="checkDraft" data-test="ai-draft-progress"
                 x-data="{ started: {{ (int) $jobStartedAt }}, now: Math.floor(Date.now() / 1000), timer: null }"
                 x-init="timer = setInterval(() => now = Math.floor(Date.now() / 1000), 500)">
                <div class="flex items-center justify-between text-sm font-semibold text-violet-900 dark:text-violet-200">
                    <span>AI is writing the draft…</span>
                    <span x-text="Math.max(0, now - started) + 's'"></span>
                </div>
                <div class="h-2 w-full overflow-hidden rounded-full bg-violet-100 dark:bg-violet-950">
                    <div class="h-full rounded-full bg-violet-600 transition-all duration-500"
                         x-bind:style="'width: ' + Math.min(95, Math.round(100 * (1 - Math.exp(-Math.max(0, now - started) / 45)))) + '%'"></div>
                </div>
                <p class="text-xs text-zinc-500 dark:text-zinc-400">A long draft can take two minutes or more. Keep this page open; the draft opens by itself. If you leave, it still appears under All posts when it is done.</p>
            </div>
        @else
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-100 pt-4 dark:border-zinc-800">
                <span class="text-xs text-zinc-500">{{ $this->remaining }} AI drafts left for you today.</span>
                <button type="submit" @disabled($this->refusal) wire:loading.attr="disabled" wire:target="write" data-test="ai-write-draft"
                        class="rounded-lg bg-violet-700 px-5 py-2 text-sm font-semibold text-white hover:bg-violet-800 disabled:opacity-50">
                    <span wire:loading.remove wire:target="write">Write draft</span>
                    <span wire:loading wire:target="write">Starting…</span>
                </button>
            </div>
        @endif
    </form>
</div>
