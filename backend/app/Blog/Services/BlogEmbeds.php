<?php

namespace App\Blog\Services;

use App\Blog\Models\BlogPost;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Vertical;
use Illuminate\Support\Collection;

/**
 * The codes staff put in a post body: [[product:UPID]], [[category:slug]] and [[vertical:slug]]. Products show as
 * live cards only while they are listed in the shop (approved, with a live best offer), so a post never shows a
 * stale price or a product nobody can buy.
 */
class BlogEmbeds
{
    public const PATTERN = '/\[\[(product|category|vertical):([A-Za-z0-9_-]{1,80})\]\]/';

    /**
     * Codes in order of first appearance, without repeats.
     *
     * @return list<array{type: string, key: string, code: string}>
     */
    public function codes(string $body): array
    {
        preg_match_all(self::PATTERN, $body, $matches, PREG_SET_ORDER);

        $codes = [];
        foreach ($matches as [$code, $type, $key]) {
            $type = strtolower($type);
            $key = $type === 'product' ? strtoupper($key) : strtolower($key);
            $codes["{$type}:{$key}"] = ['type' => $type, 'key' => $key, 'code' => "[[{$type}:{$key}]]"];
        }

        return array_values($codes);
    }

    /**
     * Products, categories and verticals the codes point to. Products are keyed by UPID and are only the listed
     * ones, loaded with what a product card needs.
     *
     * @return array{products: Collection<string, Product>, categories: Collection<string, Category>, verticals: Collection<string, Vertical>}
     */
    public function resolve(string $body): array
    {
        $codes = collect($this->codes($body));
        $upids = $codes->where('type', 'product')->pluck('key')->all();

        $products = collect();
        if ($upids !== []) {
            $productIdByUpid = ProductVariant::whereIn('upid', $upids)->pluck('product_id', 'upid');
            $listed = Product::whereIn('id', $productIdByUpid->unique()->values())
                ->where('qc_status', ProductQcStatus::Approved)
                ->whereNotNull('buy_box_listing_id')
                ->with([
                    'brand',
                    'images' => fn ($q) => $q->where('status', ProductImageStatus::Live)->orderBy('sort_order'),
                    'buyBoxListing.sellerProfile',
                    'buyBoxListing.variant',
                ])
                ->get()
                ->keyBy('id');

            foreach ($productIdByUpid as $upid => $productId) {
                if ($listed->has($productId)) {
                    $products->put((string) $upid, $listed->get($productId));
                }
            }
        }

        return [
            'products' => $products,
            'categories' => Category::where('is_active', true)->whereIn('slug', $codes->where('type', 'category')->pluck('key'))->get()->keyBy('slug'),
            'verticals' => Vertical::where('is_active', true)->whereIn('slug', $codes->where('type', 'vertical')->pluck('key'))->get()->keyBy('slug'),
        ];
    }

    /**
     * Plain-language notes for codes that will not show on the blog, for the editor.
     *
     * @return list<string>
     */
    public function problems(string $body): array
    {
        $resolved = $this->resolve($body);
        $problems = [];

        foreach ($this->codes($body) as $code) {
            if ($code['type'] === 'product' && ! $resolved['products']->has($code['key'])) {
                $problems[] = ProductVariant::where('upid', $code['key'])->exists()
                    ? "{$code['code']} is not for sale right now, so its card is hidden until it is."
                    : "{$code['code']} does not match any product.";
            } elseif ($code['type'] === 'category' && ! $resolved['categories']->has($code['key'])) {
                $problems[] = "{$code['code']} is not an active category.";
            } elseif ($code['type'] === 'vertical' && ! $resolved['verticals']->has($code['key'])) {
                $problems[] = "{$code['code']} is not an active vertical.";
            }
        }

        return $problems;
    }

    /**
     * Keep the post's product list in step with its body: every product it names, listed or not, in order.
     */
    public function syncProducts(BlogPost $post): void
    {
        $upids = collect($this->codes($post->body))->where('type', 'product')->pluck('key')->all();
        $productIdByUpid = $upids === [] ? collect() : ProductVariant::whereIn('upid', $upids)->pluck('product_id', 'upid');

        $sync = [];
        foreach ($upids as $upid) {
            $productId = $productIdByUpid->get($upid);
            if ($productId !== null && ! isset($sync[$productId])) {
                $sync[$productId] = ['position' => count($sync)];
            }
        }

        $post->products()->sync($sync);
    }
}
