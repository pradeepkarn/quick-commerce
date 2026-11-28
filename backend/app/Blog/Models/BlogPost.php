<?php

namespace App\Blog\Models;

use App\Blog\Enums\BlogPostStatus;
use App\Content\Models\ContentMedia;
use App\Models\Admin;
use App\Models\Product;
use Database\Factories\BlogPostFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A staff-written blog post (docs/prompts/blog.md).
 *
 * @property int $id
 * @property string $title
 * @property string $slug
 * @property string|null $excerpt
 * @property string $body Markdown
 * @property int|null $cover_media_id
 * @property BlogPostStatus $status
 * @property Carbon|null $published_at
 * @property int|null $author_admin_id
 * @property string|null $seo_title
 * @property string|null $seo_description
 * @property bool $noindex
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ContentMedia|null $cover
 * @property-read Admin|null $author
 * @property-read Collection<int, BlogTag> $tags
 * @property-read Collection<int, Product> $products Products named in the body, in order
 */
class BlogPost extends Model
{
    /** @use HasFactory<BlogPostFactory> */
    use HasFactory;

    /**
     * Words read per minute, for the reading time.
     */
    public const WORDS_PER_MINUTE = 200;

    protected $fillable = [
        'title', 'slug', 'excerpt', 'body', 'cover_media_id', 'status', 'published_at', 'author_admin_id',
        'seo_title', 'seo_description', 'noindex',
    ];

    protected function casts(): array
    {
        return [
            'status' => BlogPostStatus::class,
            'published_at' => 'datetime',
            'noindex' => 'boolean',
        ];
    }

    protected static function newFactory(): BlogPostFactory
    {
        return BlogPostFactory::new();
    }

    /**
     * @return BelongsTo<ContentMedia, $this>
     */
    public function cover(): BelongsTo
    {
        return $this->belongsTo(ContentMedia::class, 'cover_media_id');
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'author_admin_id');
    }

    /**
     * @return BelongsToMany<BlogTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(BlogTag::class, 'blog_post_tag')->orderBy('name');
    }

    /**
     * Products the body names with [[product:UPID]], kept in step on every save (BlogEmbeds::syncProducts).
     *
     * @return BelongsToMany<Product, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'blog_post_product')->withPivot('position')->orderBy('blog_post_product.position');
    }

    /**
     * Posts customers can read: published, with a publish date now or earlier.
     *
     * @param  Builder<BlogPost>  $query
     */
    public function scopeVisible(Builder $query): void
    {
        $query->where('status', BlogPostStatus::Published)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }

    public function isVisible(): bool
    {
        return $this->status === BlogPostStatus::Published && $this->published_at !== null && $this->published_at->lte(now());
    }

    public function isScheduled(): bool
    {
        return $this->status === BlogPostStatus::Published && $this->published_at !== null && $this->published_at->isFuture();
    }

    /**
     * Draft, Scheduled or Published, for the admin list.
     */
    public function statusLabel(): string
    {
        return match (true) {
            $this->isScheduled() => 'Scheduled',
            $this->status === BlogPostStatus::Published => 'Published',
            default => 'Draft',
        };
    }

    public function readingMinutes(): int
    {
        return max(1, (int) ceil(str_word_count(strip_tags($this->body)) / self::WORDS_PER_MINUTE));
    }

    /**
     * The summary, or the start of the body as plain text when there is none.
     */
    public function summary(int $limit = 160): string
    {
        if (filled($this->excerpt)) {
            return (string) $this->excerpt;
        }

        $plain = preg_replace('/\[\[[a-z]+:[^\]]+\]\]/i', '', $this->body) ?? $this->body;
        $plain = strip_tags(Str::markdown($plain, ['html_input' => 'strip']));

        return Str::limit(trim(preg_replace('/\s+/', ' ', $plain) ?? $plain), $limit);
    }

    public function url(): string
    {
        return route('blog.show', ['slug' => $this->slug]);
    }
}
