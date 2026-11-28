<?php

use App\Catalog\Enums\VideoCommentStatus;
use App\Catalog\Models\ProductVideo;
use App\Catalog\Models\VideoComment;
use App\Catalog\Models\VideoShare;
use App\Catalog\Services\ReelEngagementService;
use App\Models\Admin;
use App\Services\AdminActivityLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Likes, shares and comments on reels, and comment approval (docs/prompts/product-videos.md, V3b).
 */
new #[Layout('layouts.admin')] #[Title('Video engagement')] class extends Component {
    use WithPagination;

    #[Url]
    public string $tab = 'videos';

    #[Url]
    public string $sort = 'newest';

    #[Url]
    public string $comment_filter = 'pending';

    public function mount(): void
    {
        $this->authorize('catalog.qc');
        if (! in_array($this->tab, ['videos', 'comments'], true)) {
            $this->tab = 'videos';
        }
    }

    public function updatedTab(): void
    {
        $this->resetPage();
    }

    public function updatedCommentFilter(): void
    {
        $this->resetPage();
    }

    public function approveComment(int $id, ReelEngagementService $engagement): void
    {
        $this->moderate($id, VideoCommentStatus::Approved, 'video.comment_approved', $engagement);
    }

    public function rejectComment(int $id, ReelEngagementService $engagement): void
    {
        $this->moderate($id, VideoCommentStatus::Rejected, 'video.comment_rejected', $engagement);
    }

    public function hideComment(int $id, ReelEngagementService $engagement): void
    {
        $this->moderate($id, VideoCommentStatus::Hidden, 'video.comment_hidden', $engagement);
    }

    protected function moderate(int $id, VideoCommentStatus $status, string $action, ReelEngagementService $engagement): void
    {
        $this->authorize('catalog.qc');

        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();
        $comment = VideoComment::with('video')->findOrFail($id);
        $engagement->moderate($comment, $status, $admin);

        AdminActivityLogger::log($action, $comment->video->product, ['comment_id' => $comment->id, 'video_id' => $comment->product_video_id], $admin);
        unset($this->pendingCount);
    }

    /**
     * One row per video with its counts.
     */
    #[Computed]
    public function videos(): LengthAwarePaginator
    {
        $approved = fn ($q) => $q->where('status', VideoCommentStatus::Approved);
        $pending = fn ($q) => $q->where('status', VideoCommentStatus::Pending);

        $query = ProductVideo::query()
            ->where('status', 'ready')
            ->with('product')
            ->withCount(['likes', 'shares', 'comments as approved_comments_count' => $approved, 'comments as pending_comments_count' => $pending]);

        match ($this->sort) {
            'likes' => $query->orderByDesc('likes_count'),
            'shares' => $query->orderByDesc('shares_count'),
            'comments' => $query->orderByDesc('approved_comments_count'),
            default => $query->latest('id'),
        };

        return $query->paginate(20);
    }

    /**
     * Shares per video, split by where they went.
     *
     * @return array<int, array<string, int>>
     */
    #[Computed]
    public function shareBreakdown(): array
    {
        $ids = collect($this->videos->items())->pluck('id')->all();

        return VideoShare::whereIn('product_video_id', $ids)
            ->groupBy('product_video_id', 'medium')
            ->selectRaw('product_video_id, medium, COUNT(*) as n')
            ->get()
            ->groupBy('product_video_id')
            ->map(fn ($rows) => $rows->pluck('n', 'medium')->map(fn ($n) => (int) $n)->all())
            ->all();
    }

    #[Computed]
    public function comments(): LengthAwarePaginator
    {
        return VideoComment::query()
            ->with(['user', 'video.product', 'reviewer'])
            ->when($this->comment_filter !== 'all', fn ($q) => $q->where('status', $this->comment_filter))
            ->latest('id')
            ->paginate(25);
    }

    #[Computed]
    public function pendingCount(): int
    {
        return VideoComment::where('status', VideoCommentStatus::Pending)->count();
    }

    /**
     * @return array{likes: int, shares: int, comments: int}
     */
    #[Computed]
    public function totals(): array
    {
        return [
            'likes' => \App\Catalog\Models\VideoLike::count(),
            'shares' => VideoShare::count(),
            'comments' => VideoComment::where('status', VideoCommentStatus::Approved)->count(),
        ];
    }
}; ?>

<div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <a href="{{ route('admin.catalog.products') }}" wire:navigate class="text-xs font-semibold text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200">← Products & QC</a>
            <h2 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Video engagement</h2>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Likes, shares and comments on the Watch and shop reels. Comments show to customers only after you approve them.</p>
        </div>
        <dl class="grid grid-cols-3 gap-3 text-center" data-test="engagement-totals">
            @foreach (['likes' => 'Likes', 'shares' => 'Shares', 'comments' => 'Comments'] as $key => $label)
                <div class="rounded-xl border border-zinc-200 bg-white px-4 py-2 dark:border-zinc-800 dark:bg-zinc-900">
                    <dt class="text-[11px] font-semibold uppercase tracking-wider text-zinc-500">{{ $label }}</dt>
                    <dd class="text-lg font-bold text-zinc-900 dark:text-white">{{ number_format($this->totals[$key]) }}</dd>
                </div>
            @endforeach
        </dl>
    </div>

    <nav class="flex flex-wrap gap-2 text-xs">
        <button type="button" wire:click="$set('tab', 'videos')"
                class="rounded-lg px-3 py-1.5 transition {{ $tab === 'videos' ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900 font-bold' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800' }}">Videos</button>
        <button type="button" wire:click="$set('tab', 'comments')" data-test="comments-tab"
                class="flex items-center gap-1.5 rounded-lg px-3 py-1.5 transition {{ $tab === 'comments' ? 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200 font-bold' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800' }}">
            <span>Comments to approve</span>
            <span class="rounded-full bg-amber-200 px-1.5 text-[10px] font-bold text-amber-900 dark:bg-amber-900 dark:text-amber-200" data-test="pending-comments-count">{{ $this->pendingCount }}</span>
        </button>
    </nav>

    @if ($tab === 'videos')
        <div class="flex items-center gap-2 text-xs">
            <label for="sort" class="text-zinc-500">Sort by</label>
            <select id="sort" wire:model.live="sort" class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white">
                <option value="newest">Newest videos</option>
                <option value="likes">Most likes</option>
                <option value="shares">Most shares</option>
                <option value="comments">Most comments</option>
            </select>
        </div>

        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
            <table class="w-full text-left text-sm">
                <thead class="bg-zinc-50 text-[11px] font-bold uppercase tracking-wider text-zinc-500 dark:bg-zinc-800/60">
                    <tr>
                        <th class="px-4 py-3">Video</th>
                        <th class="px-4 py-3">Review</th>
                        <th class="px-4 py-3 text-right">Likes</th>
                        <th class="px-4 py-3">Shares</th>
                        <th class="px-4 py-3 text-right">Comments</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($this->videos as $video)
                        <tr wire:key="v-{{ $video->id }}" data-test="engagement-row">
                            <td class="px-4 py-3">
                                <div class="flex items-center gap-3">
                                    @if ($video->posterUrl())
                                        <img src="{{ $video->posterUrl() }}" alt="" class="h-16 w-9 shrink-0 rounded object-cover" loading="lazy" />
                                    @endif
                                    <div class="min-w-0">
                                        <p class="line-clamp-2 font-semibold text-zinc-900 dark:text-white">{{ $video->product?->title }}</p>
                                        <p class="text-xs text-zinc-500">{{ $video->durationLabel() }} · added @date($video->created_at, 'j M Y')</p>
                                    </div>
                                </div>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ $video->review_status->label() }}
                                @if ($video->reviewed_at)
                                    <span class="block text-zinc-400">@date($video->reviewed_at, 'j M Y')</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right font-bold">{{ number_format($video->likes_count) }}</td>
                            <td class="px-4 py-3 text-xs">
                                <span class="font-bold text-sm">{{ number_format($video->shares_count) }}</span>
                                @if ($breakdown = $this->shareBreakdown[$video->id] ?? null)
                                    <span class="block text-zinc-500">
                                        {{ collect($breakdown)->map(fn ($n, $m) => (VideoShare::MEDIUMS[$m] ?? $m).' '.$n)->implode(' · ') }}
                                    </span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right text-xs">
                                <span class="text-sm font-bold">{{ number_format($video->approved_comments_count) }}</span>
                                @if ($video->pending_comments_count > 0)
                                    <span class="block text-amber-700 dark:text-amber-400">{{ $video->pending_comments_count }} waiting</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-10 text-center text-sm text-zinc-500">No videos yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $this->videos->links() }}
    @else
        <div class="flex items-center gap-2 text-xs">
            <label for="comment-filter" class="text-zinc-500">Show</label>
            <select id="comment-filter" wire:model.live="comment_filter" class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-white">
                <option value="pending">Waiting for approval</option>
                <option value="approved">Approved</option>
                <option value="rejected">Not approved</option>
                <option value="hidden">Hidden</option>
                <option value="all">All</option>
            </select>
        </div>

        <div class="space-y-3">
            @forelse ($this->comments as $comment)
                <div wire:key="c-{{ $comment->id }}" data-test="comment-row" class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <p class="text-xs text-zinc-500">
                                <span class="font-semibold text-zinc-800 dark:text-zinc-200">{{ $comment->user?->name }}</span>
                                (shown as {{ $comment->authorName() }}) · @datetime($comment->created_at) · on
                                <span class="font-medium">{{ $comment->video?->product?->title }}</span>
                            </p>
                            <p class="mt-1.5 whitespace-pre-line break-words text-sm text-zinc-900 dark:text-white">{{ $comment->body }}</p>
                            <p class="mt-1 text-[11px] text-zinc-400">
                                {{ $comment->status->label() }}
                                @if ($comment->reviewer) · by {{ $comment->reviewer->name }} @datetime($comment->reviewed_at) @endif
                            </p>
                        </div>
                        <div class="flex shrink-0 gap-2">
                            @if ($comment->status !== VideoCommentStatus::Approved)
                                <button type="button" wire:click="approveComment({{ $comment->id }})" data-test="approve-comment"
                                        class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">Approve</button>
                            @endif
                            @if ($comment->status === VideoCommentStatus::Pending)
                                <button type="button" wire:click="rejectComment({{ $comment->id }})" data-test="reject-comment"
                                        class="rounded-lg border border-red-200 bg-red-50 px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-100 dark:border-red-900/50 dark:bg-red-950/50 dark:text-red-300">Reject</button>
                            @elseif ($comment->status === VideoCommentStatus::Approved)
                                <button type="button" wire:click="hideComment({{ $comment->id }})" data-test="hide-comment"
                                        class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">Hide</button>
                            @endif
                        </div>
                    </div>
                </div>
            @empty
                <p class="rounded-xl border border-dashed border-zinc-300 p-8 text-center text-sm text-zinc-500 dark:border-zinc-700">No comments here.</p>
            @endforelse
        </div>
        {{ $this->comments->links() }}
    @endif
</div>
