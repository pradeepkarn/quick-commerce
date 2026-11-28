<?php

namespace App\Catalog\Services;

use App\Enums\ProductQcStatus;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * The lamp-focused home page (docs/prompts/home-lamps.md): every lamp on sale in the shop, and its collections,
 * worked out from the products themselves so new ones join automatically.
 */
class HomeFocus
{
    public const CACHE_KEY = 'catalog.home-focus';

    public const MIN_IN_COLLECTION = 2;

    /**
     * Collections in display order: title, a short line, and the whole words that put a product in it.
     * "personalised" also takes products that ask the customer for details.
     */
    public const COLLECTIONS = [
        'devotional' => ['title' => 'Devotional lamps', 'line' => 'Krishna, Ganesha, Ram, Durga and more', 'words' => ['krishna', 'kanha', 'ganesha', 'ganesh', 'ganpati', 'shiva', 'shiv', 'mahadev', 'hanuman', 'ram', 'durga', 'lakshmi', 'laxmi', 'saraswati', 'om', 'buddha', 'sai', 'radha', 'jesus']],
        'personalised' => ['title' => 'Personalised lamps', 'line' => 'With a name or photo you choose', 'words' => ['name', 'names', 'photo', 'personalised', 'personalized', 'custom', 'customised', 'customized']],
        'couples' => ['title' => 'Couples and love', 'line' => 'For anniversaries and loved ones', 'words' => ['couple', 'couples', 'anniversary', 'love', 'heart', 'valentine', 'wedding']],
        'kids' => ['title' => 'Kids and cartoons', 'line' => 'Bedtime favourites for little ones', 'words' => ['kid', 'kids', 'baby', 'cartoon', 'birthday', 'unicorn', 'superhero', 'doll', 'school', 'child', 'children']],
        'plug-in' => ['title' => 'Plug-in night lamps', 'line' => 'Straight into the wall socket', 'words' => ['plug-in', 'plug in', 'plugin']],
        'colour-changing' => ['title' => 'Colour-changing lamps', 'line' => 'Several colours in one lamp', 'words' => ['colour changing', 'color changing', 'colour-changing', 'color-changing', '7-colour', '7 colour', '7-color', '7 color', 'rgb', 'multicolour', 'multicolor']],
    ];

    /**
     * Whether the home page markets the lamps (`catalog.home_focus`), with something on sale to show.
     */
    public function enabled(): bool
    {
        return (bool) config('catalog.home_focus', true) && $this->onSale()->exists();
    }

    /**
     * Every lamp the shop has on sale, in any category: approved, on a live listing, and called a lamp, light or LED
     * in its title (so name plates, stickers and toys stay out of the lamp sections).
     *
     * @return Builder<Product>
     */
    public function onSale(): Builder
    {
        return Product::query()
            ->where('products.qc_status', ProductQcStatus::Approved)
            ->whereNotNull('products.buy_box_listing_id')
            ->where(fn (Builder $q) => $q->where('products.title', 'like', '%lamp%')
                ->orWhere('products.title', 'like', '%light%')
                ->orWhere('products.title', 'like', '% led %')
                ->orWhere('products.title', 'like', 'led %'));
    }

    /**
     * Each collection with at least two products on sale: its title, line and product ids (newest first).
     *
     * @return array<string, array{title: string, line: string, ids: list<int>}>
     */
    public function collections(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        /** @var array<string, array{title: string, line: string, ids: list<int>}> $collections */
        $collections = Cache::remember(self::CACHE_KEY, 600, function () {
            $products = $this->onSale()->orderByDesc('products.id')->get(['products.id', 'products.title', 'products.personalisation']);
            $result = [];

            foreach (self::COLLECTIONS as $key => $collection) {
                // Whole words only, so "ram" does not match "frame"
                $pattern = '/(?<![a-z])('.implode('|', array_map(fn (string $w) => preg_quote($w, '/'), $collection['words'])).')(?![a-z])/i';
                $ids = [];
                foreach ($products as $product) {
                    $asksForDetails = $key === 'personalised' && ! empty($product->personalisation['fields'] ?? null);
                    if ($asksForDetails || preg_match($pattern, (string) $product->title) === 1) {
                        $ids[] = (int) $product->id;
                    }
                }
                if (count($ids) >= self::MIN_IN_COLLECTION) {
                    $result[$key] = ['title' => $collection['title'], 'line' => $collection['line'], 'ids' => $ids];
                }
            }

            return $result;
        });

        return $collections;
    }

    /**
     * One collection's product ids, or null when the key is unknown or the collection is not shown.
     *
     * @return list<int>|null
     */
    public function idsFor(string $key): ?array
    {
        return $this->collections()[$key]['ids'] ?? null;
    }
}
