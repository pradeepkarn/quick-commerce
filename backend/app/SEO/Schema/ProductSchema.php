<?php

namespace App\SEO\Schema;

use App\Enums\ProductImageStatus;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Reviews\Models\ProductReview;
use App\Reviews\Models\ReviewSummary;
use App\SEO\Feeds\GoogleShoppingFeed;

/**
 * schema.org Product for one variant page. Every value comes from what the page itself shows:
 * the variant's buy-box listing for the offer, the approved-only review summary for the rating
 * pill, and the newest approved reviews (the reviews section's first page).
 */
class ProductSchema
{
    /**
     * @param  iterable<ProductReview>  $reviews
     * @return array<string, mixed>
     */
    public static function build(
        Product $product,
        ProductVariant $variant,
        ?Listing $listing,
        ?ReviewSummary $summary,
        iterable $reviews,
        string $url,
    ): array {
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $product->title,
            'url' => $url,
            'sku' => $variant->upid,
        ];

        $images = self::images($product, $variant);
        if ($images !== []) {
            $schema['image'] = $images;
        }

        $description = JsonLd::text($product->description)
            ?? JsonLd::text(implode('. ', array_filter((array) $product->highlights)));
        if ($description !== null) {
            $schema['description'] = $description;
        }

        if (filled($product->brand?->name)) {
            $schema['brand'] = ['@type' => 'Brand', 'name' => $product->brand->name];
        }

        // Only barcodes that are real GTIN lengths (GTIN-8, UPC-12, EAN-13, GTIN-14); anything else is a seller code
        if (preg_match('/^(\d{8}|\d{12}|\d{13}|\d{14})$/', (string) $variant->barcode)) {
            $schema['gtin'] = $variant->barcode;
        }

        // No live listing: the page says "Currently unavailable". A product its seller paused recently is still in
        // the Google Shopping feed as out of stock, so the page says the same with that price (Google compares them)
        if ($listing) {
            $schema['offers'] = self::offer($product, $listing, $url);
        } elseif ($variant->exists && ($paused = GoogleShoppingFeed::pausedListing($variant))) {
            $schema['offers'] = [...self::offer($product, $paused, $url), 'availability' => 'https://schema.org/OutOfStock'];
        }

        if ($summary && $summary->rating_count > 0) {
            $schema['aggregateRating'] = [
                '@type' => 'AggregateRating',
                // The rating pill shows one decimal place
                'ratingValue' => round($summary->rating_avg, 1),
                'reviewCount' => $summary->rating_count,
                'bestRating' => 5,
                'worstRating' => 1,
            ];

            $reviewItems = [];
            foreach ($reviews as $review) {
                $reviewItems[] = self::review($review);
            }

            if ($reviewItems !== []) {
                $schema['review'] = $reviewItems;
            }
        }

        return $schema;
    }

    /**
     * Paise to the rupee string schema.org expects, e.g. 129900 -> "1299.00".
     */
    public static function price(int $paise): string
    {
        return number_format($paise / 100, 2, '.', '');
    }

    /**
     * @return list<string>
     */
    protected static function images(Product $product, ProductVariant $variant): array
    {
        $isLive = fn ($image) => $image->status === ProductImageStatus::Live;

        $variantImages = $variant->relationLoaded('images') ? $variant->images->filter($isLive) : collect();
        $productImages = $product->relationLoaded('images') ? $product->images->filter($isLive) : collect();

        return array_values($variantImages->concat($productImages->sortByDesc('is_primary'))
            ->map(fn (ProductImage $image): ?string => $image->url())
            ->filter()
            ->unique()
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    protected static function offer(Product $product, Listing $listing, string $url): array
    {
        $offer = [
            '@type' => 'Offer',
            'url' => $url,
            'priceCurrency' => 'INR',
            'price' => self::price((int) $listing->selling_price),
            'availability' => (int) $listing->stock > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
        ];

        $seller = $listing->sellerProfile;
        if (filled($seller->store_name)) {
            $offer['seller'] = array_filter([
                '@type' => 'Organization',
                'name' => $seller->store_name,
                'url' => filled($seller->store_slug) ? route('sellers.show', ['slug' => $seller->store_slug]) : null,
            ]);
        }

        $offer['shippingDetails'] = self::shippingDetails();
        $offer['hasMerchantReturnPolicy'] = self::returnPolicy($product);

        return $offer;
    }

    /**
     * Free delivery across India, usually 3 to 7 days: 0-2 days for the seller to pack and send, 2-5 days with the
     * courier. Matches the Shipping & Delivery page and the Merchant Center shipping settings.
     *
     * @return array<string, mixed>
     */
    protected static function shippingDetails(): array
    {
        return [
            '@type' => 'OfferShippingDetails',
            'shippingRate' => ['@type' => 'MonetaryAmount', 'value' => 0, 'currency' => 'INR'],
            'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'IN'],
            'deliveryTime' => [
                '@type' => 'ShippingDeliveryTime',
                'handlingTime' => ['@type' => 'QuantitativeValue', 'minValue' => 0, 'maxValue' => 2, 'unitCode' => 'DAY'],
                'transitTime' => ['@type' => 'QuantitativeValue', 'minValue' => 2, 'maxValue' => 5, 'unitCode' => 'DAY'],
            ],
        ];
    }

    /**
     * Returns within the product type's window with a free pickup (the Returns & Refunds page). Product types that
     * cannot be returned (damage and wrong-item claims only) say so, rather than leaving the policy out.
     *
     * @return array<string, mixed>
     */
    protected static function returnPolicy(Product $product): array
    {
        $vertical = $product->vertical;
        // Personalised items (names, photos) are made to order: no change-of-mind returns, only damage claims
        if (($vertical !== null && ! $vertical->is_returnable) || $product->isPersonalised()) {
            return [
                '@type' => 'MerchantReturnPolicy',
                'applicableCountry' => 'IN',
                'returnPolicyCategory' => 'https://schema.org/MerchantReturnNotPermitted',
            ];
        }

        return [
            '@type' => 'MerchantReturnPolicy',
            'applicableCountry' => 'IN',
            'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
            'merchantReturnDays' => (int) ($vertical->return_window_days ?? config('returns.default_return_window_days', 7)),
            // The courier collects the item from the customer's address
            'returnMethod' => 'https://schema.org/ReturnByMail',
            'returnFees' => 'https://schema.org/FreeReturn',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function review(ProductReview $review): array
    {
        return array_filter([
            '@type' => 'Review',
            'author' => ['@type' => 'Person', 'name' => $review->author_name ?: 'Customer'],
            'datePublished' => $review->created_at?->toDateString(),
            'name' => JsonLd::text($review->title, 110),
            'reviewBody' => JsonLd::text($review->comment, 1000),
            'reviewRating' => [
                '@type' => 'Rating',
                'ratingValue' => (int) $review->rating,
                'bestRating' => 5,
                'worstRating' => 1,
            ],
        ], fn ($value) => $value !== null);
    }
}
