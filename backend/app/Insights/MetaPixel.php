<?php

namespace App\Insights;

use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Orders\Models\Order;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Throwable;

/**
 * Meta Pixel for Instagram and Facebook ads. Off until an admin enters a Pixel ID (Admin → Insights), and then only
 * for visitors who tapped "Allow" on the cookie banner, whose wording then says Meta measures ad visits.
 *
 * It reuses what Visitor insights already records (VisitorTracker::record): a product view becomes ViewContent, an
 * add to cart AddToCart, and so on. Events wait in the session and are sent on the next page the browser shows, so
 * one from a button press (add to cart) goes out with the following page. Product ids are variant UPIDs, the same as
 * the Google Shopping feed, so a Meta catalogue made from that feed matches.
 */
class MetaPixel
{
    public const SESSION_KEY = 'insights.meta_pixel';

    /** Events kept waiting at most; older ones are dropped */
    private const MAX_WAITING = 20;

    public function __construct(private readonly VisitorTracker $tracker) {}

    /**
     * The Pixel ID when the Pixel may run for this visitor, otherwise null.
     */
    public function pixelIdForVisitor(): ?string
    {
        try {
            $id = $this->tracker->settings()->pixelId();

            return $id !== null && $this->tracker->enabled() ? $id : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Turn a Visitor insights event into a Pixel event and keep it for the next page.
     *
     * @param  array<string, mixed>  $meta
     */
    public function capture(string $type, ?string $subjectType, ?int $subjectId, array $meta, ?string $searchQuery): void
    {
        try {
            if ($this->pixelIdForVisitor() === null || ! app()->bound('session')) {
                return;
            }

            $event = $this->translate($type, $subjectType, $subjectId, $meta, $searchQuery);
            if ($event === null) {
                return;
            }

            $waiting = Session::get(self::SESSION_KEY, []);
            $waiting = is_array($waiting) ? $waiting : [];
            $waiting[] = $event;
            Session::put(self::SESSION_KEY, array_slice($waiting, -self::MAX_WAITING));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The waiting events, removed from the session.
     *
     * @return list<array{event: string, params: array<string, mixed>, id: string|null}>
     */
    public function pull(): array
    {
        if (! app()->bound('session')) {
            return [];
        }

        $waiting = Session::pull(self::SESSION_KEY, []);

        return is_array($waiting) ? array_values($waiting) : [];
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array{event: string, params: array<string, mixed>, id: string|null}|null
     */
    protected function translate(string $type, ?string $subjectType, ?int $subjectId, array $meta, ?string $searchQuery): ?array
    {
        return match ($type) {
            'product_view' => $this->productView($subjectId, $meta),
            'add_to_cart' => $this->addToCart($subjectId, $meta),
            'add_to_wishlist' => $subjectType === 'product' && $subjectId
                ? $this->event('AddToWishlist', ['content_ids' => $this->productUpids($subjectId), 'content_type' => 'product'])
                : null,
            'checkout_started' => $this->event('InitiateCheckout', array_filter([
                'num_items' => isset($meta['listing_ids']) && is_array($meta['listing_ids']) ? count($meta['listing_ids']) : 1,
                'currency' => 'INR',
            ])),
            'order_placed' => $this->purchase($meta),
            'search' => filled($searchQuery) ? $this->event('Search', ['search_string' => (string) $searchQuery]) : null,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array{event: string, params: array<string, mixed>, id: string|null}|null
     */
    protected function productView(?int $productId, array $meta): ?array
    {
        if (! $productId) {
            return null;
        }

        $upid = isset($meta['variant_id']) ? ProductVariant::whereKey((int) $meta['variant_id'])->value('upid') : null;
        $price = Product::whereKey($productId)->value('min_price');

        return $this->event('ViewContent', array_filter([
            'content_ids' => $upid ? [(string) $upid] : $this->productUpids($productId),
            'content_type' => 'product',
            'value' => $price ? round(((int) $price) / 100, 2) : null,
            'currency' => $price ? 'INR' : null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array{event: string, params: array<string, mixed>, id: string|null}|null
     */
    protected function addToCart(?int $listingId, array $meta): ?array
    {
        if (! $listingId) {
            return null;
        }

        $upid = ProductVariant::whereKey(Listing::whereKey($listingId)->value('product_variant_id'))->value('upid');
        $qty = max(1, (int) ($meta['qty'] ?? 1));
        $price = (float) ($meta['price'] ?? 0);   // paise

        return $this->event('AddToCart', array_filter([
            'content_ids' => $upid ? [(string) $upid] : null,
            'content_type' => 'product',
            'value' => $price > 0 ? round($price * $qty / 100, 2) : null,
            'currency' => $price > 0 ? 'INR' : null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array{event: string, params: array<string, mixed>, id: string|null}|null
     */
    protected function purchase(array $meta): ?array
    {
        $orderId = (string) ($meta['order_id'] ?? '');
        $order = $orderId !== '' ? Order::find($orderId) : null;
        // Only on the buyer's own browser
        if (! $order || (int) $order->user_id !== Auth::guard('web')->id()) {
            return null;
        }

        return $this->event('Purchase', [
            'value' => round(((int) $order->grand_total) / 100, 2),
            'currency' => 'INR',
            'num_items' => max(1, (int) ($meta['items'] ?? 1)),
        ], 'order-'.$orderId);
    }

    /**
     * @return list<string>
     */
    protected function productUpids(int $productId): array
    {
        $upids = ProductVariant::where('product_id', $productId)->orderBy('id')->limit(5)->pluck('upid')->all();

        return array_values(array_map(fn ($u) => (string) $u, $upids));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{event: string, params: array<string, mixed>, id: string|null}
     */
    protected function event(string $name, array $params, ?string $id = null): array
    {
        return ['event' => $name, 'params' => $params, 'id' => $id];
    }
}
