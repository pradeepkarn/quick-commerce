<?php

namespace App\Blog\Services;

use App\Ai\AiAccess;
use App\Ai\Contracts\VisionModel;
use App\Ai\Data\AiImage;
use App\Ai\Exceptions\AiRequestFailed;
use App\Ai\Models\AiRequest;
use App\Ai\Support\AiImagePreparer;
use App\Ai\Support\ClaimFilter;
use App\Blog\Enums\BlogPostStatus;
use App\Blog\Models\BlogPost;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Models\Admin;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Vertical;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * AI writes a draft blog post about one product (a spotlight), a vertical (a buying guide) or a category (gift
 * ideas), from facts the site already holds. Only products listed in the shop are offered, the draft may only
 * name those, prices and unverifiable claims are removed, and the result is saved as a Draft for staff to edit
 * and publish (docs/prompts/blog.md, B3).
 */
class BlogDraftWriter
{
    public const SUBJECTS = ['product', 'vertical', 'category'];

    /**
     * Rough length of the body in words.
     */
    public const LENGTHS = ['short' => 450, 'standard' => 800, 'long' => 1300];

    public const MAX_GUIDE_PRODUCTS = 8;

    public function __construct(
        protected VisionModel $model,
        protected AiAccess $access,
        protected AiImagePreparer $images,
        protected ClaimFilter $claims,
        protected BlogPostService $posts,
        protected BlogEmbeds $embeds,
    ) {}

    /**
     * @throws AiRequestFailed
     */
    public function write(Admin $admin, string $subject, int $subjectId, string $length = 'standard', string $notes = ''): BlogPost
    {
        if ($reason = $this->access->staffRefusal($admin)) {
            throw new AiRequestFailed($reason);
        }

        [$label, $kind, $products, $links] = $this->gather($subject, $subjectId);
        if ($products->isEmpty()) {
            throw new AiRequestFailed('There are no products on sale here yet, so there is nothing to write about.');
        }

        $words = self::LENGTHS[$length] ?? self::LENGTHS['standard'];
        $photos = $subject === 'product' ? $this->photos($products->first()) : [];
        $allowedProducts = $products->mapWithKeys(fn (Product $p) => [$this->upid($p) => true])->all();

        $instructions = $this->instructions();
        $prompt = $this->prompt($label, $kind, $products, $links, $words, trim(mb_substr($notes, 0, 300)));
        $schema = $this->schema();

        // The same subject, length and angle asked again are answered from the saved answer, free
        $answer = $this->access->runForStaff($admin, AiRequest::FEATURE_BLOG_DRAFT, $this->model->name(),
            fn () => $this->model->json($instructions, $prompt, $photos, $schema),
            AiAccess::inputKey($this->model->name(), $instructions, $prompt, $photos, $schema));

        $draft = $this->clean($answer, $allowedProducts, array_flip($links->keys()->all()), $label);

        $post = BlogPost::create([
            'title' => $draft['title'],
            'slug' => $this->posts->uniqueSlug($draft['title']),
            'excerpt' => $draft['excerpt'] ?: null,
            'body' => $draft['body'],
            'status' => BlogPostStatus::Draft,
            'author_admin_id' => $admin->id,
            'seo_title' => $draft['seo_title'] ?: null,
            'seo_description' => $draft['seo_description'] ?: null,
            'noindex' => false,
        ]);
        $this->posts->syncTags($post, $draft['tags']);
        $this->embeds->syncProducts($post);

        // The answer became a draft, so it is never reused
        $this->access->markDelivered();

        return $post;
    }

    /**
     * What the post is about: its name, what kind of post to write, the products to feature (listed only, with the
     * facts AI may use) and the category/vertical links it may add (code => name).
     *
     * @return array{0: string, 1: string, 2: Collection<int, Product>, 3: Collection<string, string>}
     */
    protected function gather(string $subject, int $id): array
    {
        if ($subject === 'product') {
            $product = $this->listed()->whereKey($id)->first()
                ?? throw new AiRequestFailed('This product is not for sale right now. Pick one that is.');
            $vertical = $product->vertical;

            return [
                $product->title,
                'a product spotlight: what this one product is, who it suits, and ideas for using or gifting it',
                collect([$product]),
                $vertical ? collect(["[[vertical:{$vertical->slug}]]" => $vertical->name]) : collect(),
            ];
        }

        if ($subject === 'vertical') {
            $vertical = Vertical::where('is_active', true)->findOrFail($id);

            return [
                $vertical->name,
                'a buying guide: how to choose, then a short section on each featured product',
                $this->listed()->where('vertical_id', $vertical->id)->orderByDesc('in_stock')->orderByDesc('id')->limit(self::MAX_GUIDE_PRODUCTS)->get(),
                collect(["[[vertical:{$vertical->slug}]]" => $vertical->name]),
            ];
        }

        if ($subject === 'category') {
            $category = Category::where('is_active', true)->findOrFail($id);
            $verticals = Vertical::where('category_id', $category->id)->where('is_active', true)->orderBy('name')->get();

            // Up to two products from each vertical, so the post covers the range
            $products = $verticals
                ->flatMap(fn (Vertical $v) => $this->listed()->where('vertical_id', $v->id)->orderByDesc('in_stock')->orderByDesc('id')->limit(2)->get())
                ->take(self::MAX_GUIDE_PRODUCTS)
                ->values();

            $links = collect(["[[category:{$category->slug}]]" => $category->name])
                ->merge($verticals->mapWithKeys(fn (Vertical $v) => ["[[vertical:{$v->slug}]]" => $v->name]));

            return [$category->name, 'a gift ideas post: picks across the range, grouped under helpful headings', $products, $links];
        }

        throw new AiRequestFailed('Pick a product, vertical or category.');
    }

    /**
     * @return Builder<Product>
     */
    protected function listed(): Builder
    {
        return Product::where('qc_status', ProductQcStatus::Approved)
            ->whereNotNull('buy_box_listing_id')
            ->with(['brand', 'vertical.category', 'buyBoxListing.variant']);
    }

    protected function upid(Product $product): string
    {
        return (string) $product->buyBoxListing?->variant?->upid;
    }

    /**
     * @return list<AiImage>
     */
    protected function photos(Product $product): array
    {
        $disk = Storage::disk('public');

        return array_values(ProductImage::where('product_id', $product->id)
            ->where('status', ProductImageStatus::Live)
            ->orderByDesc('is_primary')->orderBy('sort_order')
            ->get()
            ->filter(fn (ProductImage $image) => $disk->exists($image->path))
            ->map(fn (ProductImage $image) => $this->images->fromPath($disk->path($image->path)))
            ->filter()
            ->take((int) config('ai.max_images', 3))
            ->all());
    }

    protected function instructions(): string
    {
        return <<<'TXT'
        You write blog posts for Khilauna, an Indian online marketplace for toys, kids' room decor and gifts. Readers
        are parents and gift buyers. Write a genuinely useful post using only the facts you are given.

        Format the body in Markdown:
        - Section headings start with "## " (never a single "#"). Short paragraphs. Lists where they help.
        - Product codes look like [[product:KHP...]]. When you write about a product, put its code alone on its own
          line straight after the paragraph about it; the site turns it into a live product card with the price.
          Codes for products shown together can sit on consecutive lines.
        - Category and vertical codes like [[vertical:slug]] may be used inside a sentence; they become links.
        - Use only codes from the facts. Never invent a code, product, brand or link.

        Never:
        - write prices, discounts, offers or "on sale" (cards show the live price);
        - claim safety, certification or testing (BIS, ISI, non-toxic, BPA-free, child-safe), an age range, a
          warranty, or that something is the best, original or cheapest; only the seller can vouch for those;
        - mention other shops or marketplaces, or use emojis, ALL CAPS or exclamation marks.

        How to write (it must read like a person wrote it, not a machine):
        - Write the way a friendly shop owner talks to a parent in the shop. Plain Indian English.
        - Use easy, everyday words that a Class 8 student understands. If a short word works, use it.
        - Keep sentences short: most under 15 words, one idea each. Mix in a few longer ones so it does not sound choppy.
        - Talk to the reader as "you". Give real, small examples from daily life at home ("the corner of a study table",
          "a gift for a niece's birthday").
        - Start with something useful straight away. No warm-up lines about "today's world" or how busy parents are.
        - End when the useful part ends. No "In conclusion", no summary of what you already said.
        - Never use these words or phrases: delve, elevate, unleash, unlock, embark, journey, realm, tapestry, testament,
          nestled, seamless, seamlessly, vibrant, captivating, enchanting, whimsical, meticulously, curated,
          game-changer, must-have, look no further, whether you are … or …, in today's fast-paced world, it is worth
          noting, when it comes to, perfect for, adds a touch of, a world of, take it to the next level.
        - No dashes to join sentences (— or –); use a full stop or a comma instead.
        - Not salesy. No hype. Say plainly what the thing is, what it is good for and who might like it.
        TXT;
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  Collection<string, string>  $links
     */
    protected function prompt(string $label, string $kind, Collection $products, Collection $links, int $words, string $notes): string
    {
        $facts = $products->map(function (Product $p) {
            $brand = $p->brand && Str::lower($p->brand->name) !== 'generic' ? $p->brand->name : null;
            $lines = array_filter([
                'Code: [[product:'.$this->upid($p).']]',
                'Title: '.$p->title,
                $brand ? "Brand: {$brand}" : null,
                $p->vertical ? 'Category: '.$p->vertical->breadcrumbString() : null,
                $p->generic_name ? "Item: {$p->generic_name}" : null,
                ! empty($p->highlights) ? 'Highlights: '.collect($p->highlights)->take(5)->implode('; ') : null,
                filled($p->description) ? 'Description: '.Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags((string) $p->description)) ?? ''), 500) : null,
            ]);

            return '- '.implode("\n  ", $lines);
        })->implode("\n");

        $linkLines = $links->map(fn (string $name, string $code) => "- {$code} ({$name})")->implode("\n");

        return "Write {$kind}, about: {$label}.\n"
            ."Aim for about {$words} words in the body.\n"
            .($notes !== '' ? "Notes from our team: {$notes}\n" : '')
            ."\nProducts you may feature (use each code exactly as given):\n{$facts}\n"
            .($linkLines !== '' ? "\nLinks you may use inside sentences:\n{$linkLines}\n" : '')
            ."\nAlso give: a title (under 70 characters), a summary of one or two sentences (under 250 characters), "
            .'3 to 5 short tags, a search title (under 60 characters) and a search description (under 155 characters).';
    }

    /**
     * @return array<string, mixed>
     */
    protected function schema(): array
    {
        $string = ['type' => 'string'];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['title', 'excerpt', 'body', 'tags', 'seo_title', 'seo_description'],
            'properties' => [
                'title' => $string,
                'excerpt' => $string,
                'body' => $string,
                'tags' => ['type' => 'array', 'items' => $string],
                'seo_title' => $string,
                'seo_description' => $string,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array<string, bool>  $allowedProducts  UPID => true
     * @param  array<string, int>  $allowedLinks  code => index
     * @return array{title: string, excerpt: string, body: string, tags: list<string>, seo_title: string, seo_description: string}
     *
     * @throws AiRequestFailed
     */
    protected function clean(array $answer, array $allowedProducts, array $allowedLinks, string $label): array
    {
        $body = (string) ($answer['body'] ?? '');

        // A lone "#" heading would compete with the post title
        $body = preg_replace('/^#\s+/m', '## ', $body) ?? $body;

        // Only the codes it was given
        $body = preg_replace_callback(BlogEmbeds::PATTERN, function (array $m) use ($allowedProducts, $allowedLinks) {
            $type = strtolower($m[1]);
            if ($type === 'product') {
                $upid = strtoupper($m[2]);

                return isset($allowedProducts[$upid]) ? "[[product:{$upid}]]" : '';
            }
            $code = "[[{$type}:".strtolower($m[2]).']]';

            return isset($allowedLinks[$code]) ? $code : '';
        }, $body) ?? $body;

        $body = $this->claims->cleanMarkdown($body);
        if (mb_strlen(strip_tags($body)) < 80) {
            throw new AiRequestFailed('AI could not write a usable draft this time. Please try again.');
        }

        // Every post sends readers to products: when AI named none, list them at the end
        if (! preg_match('/\[\[product:/', $body)) {
            $body .= "\n\n## Picks from the shop\n\n".implode("\n", array_map(fn ($upid) => "[[product:{$upid}]]", array_keys($allowedProducts)));
        }

        $sentences = fn (string $text) => $this->claims->keepSentences($this->claims->oneLine($text));
        $line = fn (string $text) => ($t = $this->claims->oneLine($text)) !== '' && ! $this->claims->unverifiable($t) && ! $this->claims->mentionsPrice($t) ? $t : '';

        $title = Str::limit($line((string) ($answer['title'] ?? '')), 160, '') ?: Str::limit("{$label}: ideas from our shop", 160, '');

        $tags = array_values(collect(is_array($answer['tags'] ?? null) ? $answer['tags'] : [])
            ->map(fn ($tag) => Str::limit($line((string) $tag), 40, ''))
            ->filter()
            ->unique(fn ($tag) => Str::lower($tag))
            ->take(5)
            ->all());

        return [
            'title' => $title,
            'excerpt' => Str::limit($sentences((string) ($answer['excerpt'] ?? '')), 300, ''),
            'body' => $body,
            'tags' => $tags,
            'seo_title' => Str::limit($line((string) ($answer['seo_title'] ?? '')), 70, ''),
            'seo_description' => Str::limit($sentences((string) ($answer['seo_description'] ?? '')), 160, ''),
        ];
    }
}
