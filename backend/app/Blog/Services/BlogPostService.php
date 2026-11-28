<?php

namespace App\Blog\Services;

use App\Blog\Models\BlogPost;
use App\Blog\Models\BlogTag;
use App\Catalog\Support\CategoryLandings;
use App\Content\Services\MarkdownSanitizer;
use App\Reviews\Services\ReviewSummaryService;
use Illuminate\Support\Str;

/**
 * Slugs, tags and the safe HTML of blog posts.
 */
class BlogPostService
{
    public function __construct(
        protected MarkdownSanitizer $markdown,
        protected BlogEmbeds $embeds,
    ) {}

    /**
     * A slug made from the text that no other post uses ("wooden-toys", then "wooden-toys-2").
     */
    public function uniqueSlug(string $text, ?int $ignorePostId = null): string
    {
        $base = Str::limit(Str::slug($text), 170, '') ?: 'post';
        $base = rtrim($base, '-');
        $slug = $base;

        for ($n = 2; BlogPost::where('slug', $slug)->when($ignorePostId, fn ($q) => $q->whereKeyNot($ignorePostId))->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    /**
     * Set a post's tags from names, creating new tags. Blank and repeated names are skipped.
     *
     * @param  list<string>  $names
     */
    public function syncTags(BlogPost $post, array $names): void
    {
        $ids = collect($names)
            ->map(fn (string $name) => BlogTag::findOrCreateByName($name)?->id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $post->tags()->sync($ids);
    }

    /**
     * Tag names from a comma-separated field: "Gift ideas, Wooden toys".
     *
     * @return list<string>
     */
    public static function parseTagNames(string $input): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $input)), fn ($name) => $name !== ''));
    }

    /**
     * The body as safe HTML. The post title is the page's only h1, so headings in the body start at h2, and
     * images load lazily. A line of [[product:UPID]] codes becomes a row of live product cards; a code inside a
     * sentence becomes a link. Products not for sale, and unknown codes, are left out.
     */
    public function renderBody(string $markdown): string
    {
        $html = $this->markdown->render($markdown);

        $html = preg_replace('/<(\/?)h1(\s|>)/i', '<$1h2$2', $html) ?? $html;
        $html = preg_replace('/<img(?![^>]*\bloading=)/i', '<img loading="lazy"', $html) ?? $html;
        $html = $this->renderEmbeds($markdown, $html);

        // Links leaving the site do not pass on the site's ranking and open safely
        return preg_replace_callback('/<a\s+href="(https?:\/\/[^"]+)"/i', function (array $m) {
            $host = parse_url($m[1], PHP_URL_HOST);

            return $host && $host !== parse_url(config('app.url'), PHP_URL_HOST)
                ? '<a href="'.$m[1].'" rel="nofollow noopener" target="_blank"'
                : $m[0];
        }, $html) ?? $html;
    }

    /**
     * Swap the codes in rendered HTML for cards and links.
     */
    protected function renderEmbeds(string $markdown, string $html): string
    {
        if ($this->embeds->codes($markdown) === []) {
            return $html;
        }

        $resolved = $this->embeds->resolve($markdown);

        // A paragraph holding only product codes: one row of cards
        $html = preg_replace_callback('/<p>((?:\s*\[\[product:[A-Za-z0-9_-]+\]\]\s*)+)<\/p>/', function (array $m) use ($resolved) {
            preg_match_all('/\[\[product:([A-Za-z0-9_-]+)\]\]/', $m[1], $found);
            $products = collect($found[1])
                ->map(fn ($upid) => $resolved['products']->get(strtoupper($upid)))
                ->filter()
                ->unique('id')
                ->values();

            if ($products->isEmpty()) {
                return '';
            }

            return view('components.blog.product-embeds', [
                'products' => $products,
                'summaries' => app(ReviewSummaryService::class)->getSummariesForProducts($products->pluck('id')->all()),
            ])->render();
        }, $html) ?? $html;

        // Codes inside a sentence: a link, or nothing when they no longer lead anywhere
        return preg_replace_callback(BlogEmbeds::PATTERN, function (array $m) use ($resolved) {
            $type = strtolower($m[1]);
            $key = $type === 'product' ? strtoupper($m[2]) : strtolower($m[2]);

            [$url, $label] = match ($type) {
                'product' => ($product = $resolved['products']->get($key))
                    ? [route('product.show', ['slug' => $product->slug, 'upid' => $key]), $product->title]
                    : [null, null],
                'category' => ($category = $resolved['categories']->get($key))
                    ? [route('products.index', ['category' => $category->slug]), $category->name]
                    : [null, null],
                default => ($vertical = $resolved['verticals']->get($key))
                    ? [CategoryLandings::verticalUrl($vertical->slug), $vertical->name]
                    : [null, null],
            };

            return $url ? '<a href="'.e($url).'">'.e($label).'</a>' : '';
        }, $html) ?? $html;
    }
}
