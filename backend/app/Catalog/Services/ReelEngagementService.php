<?php

namespace App\Catalog\Services;

use App\Catalog\Enums\VideoCommentStatus;
use App\Catalog\Models\ProductVideo;
use App\Catalog\Models\VideoComment;
use App\Catalog\Models\VideoLike;
use App\Catalog\Models\VideoShare;
use App\Insights\VisitorTracker;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Likes, shares and comments on reels (docs/prompts/product-videos.md, V3b).
 *
 * Likes: signed-in customers on the account, guests for the browser session (a random token in the session, the way
 * the guest wishlist works; no cookie consent needed), moved to the account on sign-in without counting twice.
 * Shares: counted by where they went. Comments: signed-in customers only, shown to others once admin approves.
 */
class ReelEngagementService
{
    public const SESSION_KEY = 'reel_guest';

    public const COMMENT_MAX = 300;

    public const COMMENTS_PER_HOUR = 5;

    public const COMMENTS_SHOWN = 50;

    private const EMAIL = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';

    /** Handle@bank, e.g. name@okaxis (no dot after the @). */
    private const UPI = '/(?<![\w.\-])[\w.\-]{2,}@[a-z]{2,}(?![\w.@])/i';

    /** Indian mobile numbers, with an optional +91 / 0 and one space or dash in the middle. */
    private const PHONE = '/(?<!\d)(?:\+?91[\s\-]?|0)?[6-9]\d{4}[\s\-]?\d{5}(?!\d)/';

    /**
     * Likes, shares and approved comments per video.
     *
     * @param  list<int>  $videoIds
     * @return array<int, array{likes: int, shares: int, comments: int}>
     */
    public function counts(array $videoIds): array
    {
        $likes = VideoLike::whereIn('product_video_id', $videoIds)->groupBy('product_video_id')->selectRaw('product_video_id, COUNT(*) as n')->pluck('n', 'product_video_id');
        $shares = VideoShare::whereIn('product_video_id', $videoIds)->groupBy('product_video_id')->selectRaw('product_video_id, COUNT(*) as n')->pluck('n', 'product_video_id');
        $comments = VideoComment::whereIn('product_video_id', $videoIds)->where('status', VideoCommentStatus::Approved)
            ->groupBy('product_video_id')->selectRaw('product_video_id, COUNT(*) as n')->pluck('n', 'product_video_id');

        $counts = [];
        foreach ($videoIds as $id) {
            $counts[$id] = ['likes' => (int) ($likes[$id] ?? 0), 'shares' => (int) ($shares[$id] ?? 0), 'comments' => (int) ($comments[$id] ?? 0)];
        }

        return $counts;
    }

    /**
     * Which of these videos the current visitor has liked.
     *
     * @param  list<int>  $videoIds
     * @return list<int>
     */
    public function likedIds(array $videoIds): array
    {
        $query = VideoLike::whereIn('product_video_id', $videoIds);
        $user = $this->user();
        if ($user !== null) {
            $query->where('user_id', $user->id);
        } elseif (($token = $this->guestToken(false)) !== null) {
            $query->where('guest_token', $token);
        } else {
            return [];
        }

        return array_values($query->pluck('product_video_id')->map(fn ($id) => (int) $id)->all());
    }

    /**
     * Likes the video, or takes the like back. Returns whether it is liked now.
     */
    public function toggleLike(ProductVideo $video): bool
    {
        $user = $this->user();
        $owner = $user !== null ? ['user_id' => $user->id] : ['guest_token' => $this->guestToken()];
        $existing = VideoLike::where('product_video_id', $video->id)->where($owner)->first();

        if ($existing !== null) {
            $existing->delete();

            return false;
        }

        VideoLike::query()->insertOrIgnore([...$owner, 'product_video_id' => $video->id, 'created_at' => now(), 'updated_at' => now()]);
        app(VisitorTracker::class)->record('video_like', 'product', $video->product_id);

        return true;
    }

    /**
     * Moves the session's guest likes to the account: a video the account already liked keeps one like.
     */
    public function mergeGuestLikes(User $user): int
    {
        $token = $this->guestToken(false);
        session()->forget(self::SESSION_KEY);
        if ($token === null) {
            return 0;
        }

        return DB::transaction(function () use ($user, $token) {
            $already = VideoLike::where('user_id', $user->id)->pluck('product_video_id')->all();
            VideoLike::where('guest_token', $token)->whereIn('product_video_id', $already)->delete();

            return VideoLike::where('guest_token', $token)->update(['user_id' => $user->id, 'guest_token' => null, 'updated_at' => now()]);
        });
    }

    public function recordShare(ProductVideo $video, string $medium): void
    {
        if (! array_key_exists($medium, VideoShare::MEDIUMS)) {
            return;
        }

        VideoShare::create(['product_video_id' => $video->id, 'user_id' => $this->user()?->id, 'medium' => $medium]);
    }

    /**
     * Approved comments, newest first, plus the viewer's own not-yet-approved ones.
     *
     * @return Collection<int, VideoComment>
     */
    public function comments(ProductVideo $video, ?User $viewer = null): Collection
    {
        return VideoComment::query()
            ->with('user')
            ->where('product_video_id', $video->id)
            ->where(function ($q) use ($viewer) {
                $q->where('status', VideoCommentStatus::Approved);
                if ($viewer !== null) {
                    $q->orWhere(fn ($own) => $own->where('user_id', $viewer->id)->whereIn('status', [VideoCommentStatus::Pending, VideoCommentStatus::Rejected]));
                }
            })
            ->latest('id')
            ->limit(self::COMMENTS_SHOWN)
            ->get();
    }

    /**
     * Why this comment cannot be posted, or null when it is fine.
     */
    public function commentProblem(string $body): ?string
    {
        $body = trim($body);
        if ($body === '') {
            return 'Write a comment first.';
        }
        if (mb_strlen($body) > self::COMMENT_MAX) {
            return 'Keep it to '.self::COMMENT_MAX.' characters.';
        }
        // Emails and phone numbers first, so "name@site.com" is reported as an email, not a link
        $problems = [];
        if (preg_match(self::EMAIL, $body)) {
            $problems[] = 'an email address';
        }
        if (preg_match(self::UPI, (string) preg_replace(self::EMAIL, ' ', $body))) {
            $problems[] = 'a UPI ID';
        }
        if (preg_match(self::PHONE, $body)) {
            $problems[] = 'a phone number';
        }
        if ($problems !== []) {
            return 'Please leave out '.implode(' and ', $problems).'.';
        }

        if (preg_match('~(https?://|www\.|\b[a-z0-9-]+\.(com|in|net|org|co|io|me|ly|link|xyz|shop|app)\b)~i', $body)) {
            return 'Please leave out links.';
        }

        return null;
    }

    /**
     * A signed-in customer's comment, waiting for admin approval.
     *
     * @throws ValidationException
     */
    public function postComment(User $user, ProductVideo $video, string $body): VideoComment
    {
        if (($problem = $this->commentProblem($body)) !== null) {
            throw ValidationException::withMessages(['comment' => $problem]);
        }

        $recent = VideoComment::where('user_id', $user->id)->where('created_at', '>=', now()->subHour())->count();
        if ($recent >= self::COMMENTS_PER_HOUR) {
            throw ValidationException::withMessages(['comment' => 'You have posted a lot of comments. Please try again in a while.']);
        }

        return VideoComment::create([
            'product_video_id' => $video->id,
            'user_id' => $user->id,
            'body' => Str::squish(trim($body)),
            'status' => VideoCommentStatus::Pending,
        ]);
    }

    public function deleteOwnComment(User $user, int $commentId): bool
    {
        return VideoComment::where('id', $commentId)->where('user_id', $user->id)->delete() > 0;
    }

    public function moderate(VideoComment $comment, VideoCommentStatus $status, ?Admin $admin): void
    {
        $comment->update(['status' => $status, 'reviewed_at' => now(), 'reviewed_by_admin_id' => $admin?->id]);
    }

    /**
     * The guest's like token for this session; created only when asked to.
     */
    private function guestToken(bool $create = true): ?string
    {
        $token = session()->get(self::SESSION_KEY);
        if (is_string($token) && strlen($token) === 40) {
            return $token;
        }
        if (! $create) {
            return null;
        }

        $token = Str::random(40);
        session()->put(self::SESSION_KEY, $token);

        return $token;
    }

    private function user(): ?User
    {
        $user = Auth::guard('web')->user();

        return $user instanceof User ? $user : null;
    }
}
