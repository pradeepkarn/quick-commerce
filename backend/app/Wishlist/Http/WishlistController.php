<?php

namespace App\Wishlist\Http;

use App\Enums\ProductQcStatus;
use App\Insights\VisitorTracker;
use App\Models\Product;
use App\Wishlist\WishlistService;
use Illuminate\Http\JsonResponse;

/**
 * Saves a product to the wishlist, or removes it (docs/prompts/wishlist-share.md).
 */
class WishlistController
{
    public function toggle(Product $product, WishlistService $wishlist): JsonResponse
    {
        // Only products the shop shows can be saved; removing always works
        if (! $wishlist->has($product->id) && $product->qc_status !== ProductQcStatus::Approved) {
            abort(404);
        }

        $wasSaved = $wishlist->has($product->id);
        $saved = $wishlist->toggle($product->id);

        if ($saved && ! $wasSaved) {
            app(VisitorTracker::class)->record('add_to_wishlist', 'product', $product->id);
        }

        return response()->json([
            'saved' => $saved,
            'full' => ! $saved && ! $wasSaved,
            'count' => $wishlist->count(),
        ]);
    }
}
