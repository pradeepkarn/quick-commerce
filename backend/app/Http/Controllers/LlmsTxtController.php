<?php

namespace App\Http\Controllers;

use App\Blog\Models\BlogPost;
use App\Catalog\Services\HomeFocus;
use App\Content\Enums\PageStatus;
use App\Content\Enums\PageType;
use App\Content\Models\ContentPage;
use App\SEO\SeoData;
use Illuminate\Http\Response;

/**
 * /llms.txt (llmstxt.org): a short, plain guide to the shop for AI search tools such as ChatGPT, Perplexity and
 * Google's AI answers, with links to the main collections, blog posts and policy pages. Built from live data, so new
 * posts and collections appear on their own. Off wherever search engines are kept out (SEO_INDEXING).
 */
class LlmsTxtController extends Controller
{
    public function __invoke(HomeFocus $focus): Response
    {
        if (! SeoData::indexingAllowed()) {
            return response("# Khilauna\n\nThis copy of the site is not public.\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $lines = [
            '# Khilauna',
            '',
            '> Khilauna is an Indian online shop for acrylic LED table lamps, 3D night lamps and personalised gifts, '
                .'sold by verified sellers. Customers can pay cash on delivery, and eligible items have easy returns.',
            '',
            'Most lamps have a design engraved on clear acrylic that glows when the LED base is switched on. '
                .'Popular themes are devotional (Krishna, Ganesha, Durga, Ram), personalised with a name or photo, '
                .'couples, kids and cartoons, anime, and festivals such as Chhath Puja. Prices are in Indian rupees.',
            '',
            '## Shop',
            '',
            '- ['.'All products'.']('.route('products.index').'): every product on sale, with filters',
        ];

        foreach ($focus->collections() as $key => $collection) {
            $lines[] = '- ['.$collection['title'].']('.route('products.index', ['collection' => $key]).'): '.$collection['line'];
        }

        $posts = BlogPost::visible()->where('noindex', false)->orderByDesc('published_at')->limit(30)->get(['title', 'slug', 'excerpt', 'body']);
        if ($posts->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '## Blog';
            $lines[] = '';
            foreach ($posts as $post) {
                $lines[] = '- ['.$this->oneLine($post->title).']('.$post->url().'): '.$this->oneLine($post->summary(200));
            }
        }

        $pages = ContentPage::query()
            ->where('status', PageStatus::Published)
            ->where('type', PageType::Static)
            ->orderBy('title')
            ->get(['title', 'slug']);

        $lines[] = '';
        $lines[] = '## Help and policies';
        $lines[] = '';
        foreach ($pages as $page) {
            $lines[] = '- ['.$this->oneLine($page->title).']('.route('content.page', ['slug' => $page->slug]).')';
        }
        $lines[] = '- [Grievance officer]('.route('grievance-officer').')';
        if (config('catalog.sell_page_public')) {
            $lines[] = '';
            $lines[] = '## For sellers';
            $lines[] = '';
            $lines[] = '- [Sell on '.brand_name().']('.route('sell').'): how selling works, what you need, payouts and delivery';
        }

        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /**
     * Text on a single line, so a title or summary cannot break the list.
     */
    protected function oneLine(?string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $text)));
    }
}
