<?php

namespace App\SEO\Redirects;

use App\Enums\ListingStatus;
use App\Enums\ProductQcStatus;
use App\Enums\VariantQcStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Cache;

/**
 * Finds today's product for an old product address (docs/prompts/redirects.md, R2), so old links and Google results
 * land on the product itself rather than a search.
 *
 * Old product codes (gkd1006, khl1004) do not match today's SKUs, so the match is by the words of the name: an
 * address that is exactly a product's current address first; then the product sharing the most distinctive words,
 * preferring products on sale, and only when that product is clearly ahead of the next one.
 */
class ProductMatcher
{
    /** Words that say nothing about which product it is */
    public const STOP_WORDS = [
        'giftkidukan', 'khilauna', 'the', 'and', 'for', 'with', 'from', 'of', 'in', 'a', 'to', 'by', 'on', 'your', 'you',
        'cm', 'led', 'lamp', 'lamps', 'night', 'table', 'light', 'lights', 'toy', 'toys', 'fun', 'glow', 'warm', 'white',
        'yellow', 'multicolor', 'multicolour', 'color', 'colour', 'colorful', 'rgb', 'acrylic', 'plug', 'illusion', 'gift',
        'desk', 'bedroom', 'bedside', 'decor', 'decoration', 'made', 'india', 'lord', 'shri', 'sacred', 'divine', 'cute',
        'little', 'adorable', 'engaging', 'educational', 'learning', 'ultimate', 'smart', 'meet', 'kids', 'set',
        'pcs', 'pieces', 'piece', 'new', 'best', 'premium', 'quality', 'mdf',
    ];

    public const CACHE_SECONDS = 86400;

    /**
     * The product an old address slug most likely means, or null when nothing is a clear match.
     */
    public function match(string $oldSlug): ?Product
    {
        $oldSlug = strtolower(trim($oldSlug, '/'));
        if ($oldSlug === '') {
            return null;
        }

        $id = Cache::remember('seo.product-match.'.md5($oldSlug), self::CACHE_SECONDS, function () use ($oldSlug) {
            return $this->find($oldSlug)->id ?? 0;
        });

        return $id ? Product::with('variants')->find($id) : null;
    }

    /**
     * The product's address, with its first approved variant (any variant when none is approved).
     */
    public function urlFor(Product $product): ?string
    {
        $variant = $product->variants->first(fn (ProductVariant $v) => $v->qc_status === VariantQcStatus::Approved)
            ?? $product->variants->first();

        return $variant ? route('product.show', ['slug' => $product->slug, 'upid' => $variant->upid], false) : null;
    }

    protected function find(string $oldSlug): ?Product
    {
        $products = Product::query()->where('qc_status', ProductQcStatus::Approved)->get(['id', 'title', 'slug']);
        $onSale = array_flip(Product::query()
            ->where('qc_status', ProductQcStatus::Approved)
            ->whereHas('listings', fn ($q) => $q->where('status', ListingStatus::Active))
            ->pluck('id')
            ->all());

        // The old address is exactly a product's address under an earlier URL pattern
        if ($exact = $products->firstWhere('slug', $oldSlug)) {
            return $exact;
        }

        $wanted = self::words($oldSlug);
        if ($wanted === []) {
            return null;
        }

        /** @var list<array{product: Product, shared: int}> $scored */
        $scored = [];
        foreach ($products as $product) {
            $shared = count(array_intersect($wanted, self::words($product->title.' '.$product->slug)));
            if ($shared > 0) {
                $scored[] = ['product' => $product, 'shared' => $shared];
            }
        }

        // Products on sale first; the rest only with a stronger match
        $scoredOnSale = array_values(array_filter($scored, fn (array $row) => isset($onSale[$row['product']->id])));

        return $this->clearWinner($scoredOnSale, count($wanted), minimum: 1)
            ?? $this->clearWinner($scored, count($wanted), minimum: 2);
    }

    /**
     * @param  list<array{product: Product, shared: int}>  $scored
     */
    protected function clearWinner(array $scored, int $wantedCount, int $minimum): ?Product
    {
        usort($scored, fn (array $a, array $b) => $b['shared'] <=> $a['shared']);
        $best = $scored[0] ?? null;
        if (! $best) {
            return null;
        }

        $runnerUp = $scored[1]['shared'] ?? 0;
        $coverage = $best['shared'] / max(1, $wantedCount);

        return $best['shared'] >= $minimum && $coverage >= 0.5 && $best['shared'] > $runnerUp ? $best['product'] : null;
    }

    /**
     * The distinctive words of a name or address: lowercase, no stop words, product codes and sizes; a code-like
     * word keeps its name ("sukuna765" is "sukuna").
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $words = [];
        foreach (preg_split('/[^a-z0-9]+/', strtolower($text)) ?: [] as $word) {
            if (preg_match('/^(gkd|khl)\d+$/', $word)) {
                continue;
            }
            $word = (string) preg_replace('/\d+$/', '', $word);
            if (strlen($word) < 3 || preg_match('/\d/', $word) || in_array($word, self::STOP_WORDS, true)) {
                continue;
            }
            $words[] = $word;
        }

        return array_values(array_unique($words));
    }
}
