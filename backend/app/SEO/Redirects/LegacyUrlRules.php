<?php

namespace App\SEO\Redirects;

use App\Blog\Enums\BlogPostStatus;
use App\Blog\Models\BlogPost;
use App\Models\Category;
use App\Models\Vertical;
use Illuminate\Support\Str;

/**
 * Where addresses from earlier versions of the site go (docs/prompts/redirects.md). Admin redirects come first, so
 * any of these can be overridden in Admin → SEO → Redirects.
 */
class LegacyUrlRules
{
    public function __construct(
        protected ProductMatcher $products,
    ) {}

    /** Old site pages => today's address */
    public const PAGES = [
        '' => '/',
        'index.html' => '/',
        'index.htm' => '/',
        'index.php' => '/',
        'home' => '/',
        'about' => '/pages/about-us',
        'about-us' => '/pages/about-us',
        'contact' => '/pages/contact-us',
        'contact-us' => '/pages/contact-us',
        'faq' => '/pages/contact-us',
        'faqs' => '/pages/contact-us',
        'terms' => '/pages/terms-and-conditions',
        'terms-and-conditions' => '/pages/terms-and-conditions',
        'privacy' => '/pages/privacy-policy',
        'privacy-policy' => '/pages/privacy-policy',
        'returns' => '/pages/return-policy',
        'return-policy' => '/pages/return-policy',
        'refund-policy' => '/pages/return-policy',
        'shipping' => '/pages/shipping-policy',
        'shipping-policy' => '/pages/shipping-policy',
        'auth' => '/login',
        'signin' => '/login',
        'sign-in' => '/login',
        'shop' => '/products',
        'shop/products' => '/products',
        'blogs' => '/blog',
    ];

    /**
     * Today's address for an old one (a site path such as "/products?category=toys"), or null when no rule applies.
     */
    public function target(string $address): ?string
    {
        $path = strtolower(trim(rawurldecode((string) parse_url($address, PHP_URL_PATH)), '/'));

        // Old product lists: the category asked for, as today's category or vertical where one matches
        if (in_array($path, ['shop', 'shop/products', 'products'], true) && ($category = RedirectPath::param($address, 'category'))) {
            return $this->listFor($category);
        }

        if (array_key_exists($path, self::PAGES)) {
            return self::PAGES[$path];
        }

        // Old blog posts (/blogs/…, not today's /blog/…): the post with the same address if it exists, else the blog
        if (preg_match('#^blogs/([a-z0-9-]+)$#', $path, $m)) {
            $published = BlogPost::where('slug', $m[1])->where('status', BlogPostStatus::Published)->exists();

            return $published ? '/blog/'.$m[1] : '/blog';
        }

        // Old product pages: the product itself when it is a clear match, else a search for the words in the address
        if (preg_match('#^(?:shop/)?products/([a-z0-9-]+)$#', $path, $m)) {
            $product = $this->products->match($m[1]);
            if ($product && ($url = $this->products->urlFor($product))) {
                return $url;
            }

            $words = $this->productWords($m[1]);

            return $words === '' ? '/products' : '/products?'.http_build_query(['q' => $words]);
        }

        return null;
    }

    /**
     * "/products?category=…" or "?vertical=…" for an old category name, or all products when none matches.
     */
    public function listFor(string $oldCategory): string
    {
        $slug = Str::slug($oldCategory);
        $singular = Str::singular($slug);

        if (Category::where('slug', $slug)->exists()) {
            return '/products?'.http_build_query(['category' => $slug]);
        }

        $vertical = Vertical::whereIn('slug', array_unique([$slug, $singular]))->value('slug')
            ?? Vertical::where('slug', 'like', $singular.'-%')->orderBy('slug')->value('slug');

        if ($vertical) {
            return '/products?'.http_build_query(['vertical' => $vertical]);
        }

        // "soft-toys": the broader word ("toys") may be a category of its own
        $last = Str::afterLast($slug, '-');
        if ($last !== $slug && Category::where('slug', $last)->exists()) {
            return '/products?'.http_build_query(['category' => $last]);
        }

        return '/products';
    }

    /**
     * The searchable words of an old product address: no product code, store name or size details.
     */
    public function productWords(string $slug): string
    {
        $words = array_filter(explode('-', $slug), function (string $word) {
            return $word !== ''
                && ! preg_match('/^(gkd|khl)\d+$/', $word)   // old product codes
                && ! preg_match('/\d/', $word)                // sizes and model numbers
                && ! in_array($word, ['giftkidukan', 'khilauna', 'cm', 'the', 'and', 'for', 'with', 'of'], true);
        });

        return implode(' ', array_slice(array_values($words), 0, 6));
    }
}
