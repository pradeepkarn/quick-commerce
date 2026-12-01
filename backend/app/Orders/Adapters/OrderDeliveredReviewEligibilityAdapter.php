<?php

namespace App\Orders\Adapters;

use App\Reviews\Contracts\ReviewEligibilityInterface;
use App\Reviews\DTOs\EligibilityResult;
use Illuminate\Support\Facades\DB;

/**
 * Who may review a product: a customer whose app order with it was delivered. Each delivered order line can back one
 * review; editing an existing review is always allowed.
 */
class OrderDeliveredReviewEligibilityAdapter implements ReviewEligibilityInterface
{
    public function check(int $userId, int $productId): EligibilityResult
    {
        $existingReview = DB::table('product_reviews')
            ->where('reviewable_type', 'product')
            ->where('reviewable_id', $productId)
            ->where('user_id', $userId)
            ->first(['id', 'order_item_id', 'product_variant_id', 'seller_id']);
        if ($existingReview !== null) {
            return EligibilityResult::eligible(
                orderItemId: $existingReview->order_item_id !== null ? (string) $existingReview->order_item_id : null,
                variantId: $existingReview->product_variant_id !== null ? (int) $existingReview->product_variant_id : null,
                sellerId: $existingReview->seller_id !== null ? (int) $existingReview->seller_id : null,
                hasExistingReview: true,
                existingReviewId: (int) $existingReview->id,
            );
        }

        $deliveredItems = DB::table('customer_order_items')
            ->join('customer_orders', 'customer_order_items.customer_order_id', '=', 'customer_orders.id')
            ->leftJoin('listings', 'customer_order_items.listing_id', '=', 'listings.id')
            ->where('customer_orders.user_id', $userId)
            ->where('customer_orders.status', 'delivered')
            ->where('customer_order_items.product_id', $productId)
            ->orderByDesc('customer_order_items.id')
            ->get([
                'customer_order_items.id as order_item_id',
                'customer_order_items.product_variant_id',
                'listings.seller_profile_id',
            ]);

        if ($deliveredItems->isEmpty()) {
            return EligibilityResult::ineligible('Only verified buyers who have received this product can write a review.');
        }

        $claimed = DB::table('product_reviews')
            ->whereIn('order_item_id', $deliveredItems->pluck('order_item_id')->map(fn ($id) => (string) $id))
            ->pluck('order_item_id')
            ->map(fn ($id) => (string) $id)
            ->all();
        $unclaimed = $deliveredItems->first(fn ($item) => ! in_array((string) $item->order_item_id, $claimed, true));

        if ($unclaimed === null) {
            return EligibilityResult::ineligible('The purchased item(s) for this product have already been reviewed.');
        }

        return EligibilityResult::eligible(
            orderItemId: (string) $unclaimed->order_item_id,
            variantId: $unclaimed->product_variant_id !== null ? (int) $unclaimed->product_variant_id : null,
            sellerId: $unclaimed->seller_profile_id !== null ? (int) $unclaimed->seller_profile_id : null,
            hasExistingReview: false,
        );
    }
}
