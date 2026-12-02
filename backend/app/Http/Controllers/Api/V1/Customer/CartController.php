<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Coupons\Contracts\CouponEvaluatorInterface;
use App\Coupons\DTOs\CartContext;
use App\Coupons\DTOs\CartLineContext;
use App\Coupons\DTOs\CouponEvaluation;
use App\Coupons\Enums\CouponStatus;
use App\Coupons\Models\Coupon;
use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\CustomerAddress;
use App\Models\CustomerCart;
use App\Models\CustomerCartItem;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CartController
{
    private const FREE_DELIVERY_FROM = 19900;

    private const DELIVERY_FEE = 2500;

    private const SMALL_CART_BELOW = 9900;

    private const SMALL_CART_FEE = 2500;

    private const HANDLING_FEE = 500;

    /** The coupon check from the last serializeCart() call, for placing the order (redeemed with the same numbers). */
    private ?CouponEvaluation $lastCouponEvaluation = null;

    public function __construct(private readonly CouponEvaluatorInterface $couponEvaluator) {}

    public function show(Request $request): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $cart = $this->resolveCart($request);

        return response()->json(['data' => $this->serializeCart($cart)]);
    }

    public function setItem(Request $request, string $variantId): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $validator = Validator::make($request->all(), [
            'qty' => ['required', 'integer', 'min:0', 'max:99'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $qty = (int) $request->input('qty');
        $variant = ctype_digit($variantId)
            ? ProductVariant::query()->with('product')->find((int) $variantId)
            : null;

        if (! $variant) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Product variant not found.']], 404);
        }

        $cart = $this->resolveCart($request);

        if ($qty === 0) {
            CustomerCartItem::query()
                ->where('customer_cart_id', $cart->id)
                ->where('product_variant_id', $variant->id)
                ->delete();
        } else {
            $listing = $this->activeListingForVariant($variant);
            if (! $listing || $listing->stock <= 0) {
                return response()->json(['error' => ['code' => 'out_of_stock', 'message' => 'This item is out of stock.']], 409);
            }

            $maxQty = $listing->maxPerOrder();
            if ($qty > $maxQty) {
                return $this->invalid(['qty' => ["Maximum {$maxQty} allowed per order."]]);
            }

            CustomerCartItem::query()->updateOrCreate(
                [
                    'customer_cart_id' => $cart->id,
                    'product_variant_id' => $variant->id,
                ],
                ['qty' => $qty]
            );
        }

        $cart->increment('version');
        $cart->refresh();

        return response()->json(['data' => $this->serializeCart($cart)]);
    }

    public function clear(Request $request): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $cart = $this->resolveCart($request);
        $cart->items()->delete();
        $cart->coupon_code = null;
        $cart->version++;
        $cart->save();

        return response()->json(['data' => $this->serializeCart($cart)]);
    }

    /** POST /cart/coupon: apply a code when it works on this cart; otherwise say why. */
    public function applyCoupon(Request $request): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $validator = Validator::make($request->all(), ['code' => ['required', 'string', 'max:32']]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $cart = $this->resolveCart($request);
        $code = strtoupper(trim((string) $request->input('code')));
        $evaluation = $this->couponEvaluator->evaluate($this->couponContext($cart), $code);
        if (! $evaluation->isValid) {
            return $this->invalid(['code' => [$evaluation->message ?? 'This coupon cannot be used.']]);
        }

        $cart->coupon_code = $evaluation->couponCode ?? $code;
        $cart->version++;
        $cart->save();

        return response()->json(['data' => $this->serializeCart($cart)]);
    }

    /** DELETE /cart/coupon */
    public function removeCoupon(Request $request): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $cart = $this->resolveCart($request);
        if ($cart->coupon_code !== null) {
            $cart->coupon_code = null;
            $cart->version++;
            $cart->save();
        }

        return response()->json(['data' => $this->serializeCart($cart)]);
    }

    public function setTip(Request $request): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $validator = Validator::make($request->all(), [
            'tip' => ['required', 'integer', 'min:0', 'max:50000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $cart = $this->resolveCart($request);
        $cart->tip = (int) $request->input('tip');
        $cart->version++;
        $cart->save();

        return response()->json(['data' => $this->serializeCart($cart)]);
    }

    public function setAddress(Request $request): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $addressId = (string) $request->input('addressId', '');
        $address = ctype_digit($addressId)
            ? CustomerAddress::query()->where('user_id', $request->user()?->id)->find((int) $addressId)
            : null;

        if (! $address) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Address not found.']], 404);
        }

        $cart = $this->resolveCart($request);
        $cart->address_id = $address->id;
        $cart->version++;
        $cart->save();

        return response()->json(['data' => $this->serializeCart($cart)]);
    }

    public function coupons(Request $request): JsonResponse
    {
        if ($error = $this->requireStore($request)) {
            return $error;
        }

        $cart = $this->resolveCart($request);
        $context = $this->couponContext($cart);
        $now = now();

        $coupons = Coupon::query()
            ->where('status', CouponStatus::Active)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(function (Coupon $coupon) use ($context) {
                $evaluation = $this->couponEvaluator->evaluate($context, $coupon->code);

                return [
                    'code' => $coupon->code,
                    'title' => $coupon->name,
                    'description' => (string) ($coupon->description ?? ''),
                    'applicable' => $evaluation->isValid,
                    'reason' => $evaluation->isValid ? null : $evaluation->message,
                ];
            })
            ->values();

        return response()->json(['data' => $coupons]);
    }

    /** The coupon check from the last serializeCart() call (null when the cart has no working coupon). */
    public function lastCouponEvaluation(): ?CouponEvaluation
    {
        return $this->lastCouponEvaluation;
    }

    /** The cart as the Coupons module reads it: buyable lines, and the customer (user id) for per-user limits. */
    private function couponContext(CustomerCart $cart): CartContext
    {
        $cart->load('items.variant.product.vertical');
        $lines = [];
        foreach ($cart->items as $row) {
            $variant = $row->variant;
            $listing = $this->activeListingForVariant($variant);
            if (! $listing || (int) $listing->stock < (int) $row->qty) {
                continue;
            }
            $price = (int) $listing->selling_price;
            $lines[] = new CartLineContext(
                lineId: (string) $variant->id,
                sellerId: (int) $listing->seller_profile_id,
                productId: (int) $variant->product_id,
                categoryIds: $variant->product->vertical?->category_id ? [(int) $variant->product->vertical->category_id] : [],
                brandId: (int) $variant->product->brand_id ?: null,
                unitPrice: $price,
                quantity: (int) $row->qty,
                lineTotal: $price * (int) $row->qty,
            );
        }

        return new CartContext(customerReference: $this->customerReference($cart), lines: $lines);
    }

    /** "u:{id}" carts belong to a signed-in customer; the Coupons module knows customers by user id. */
    private function customerReference(CustomerCart $cart): string
    {
        return str_starts_with((string) $cart->owner_key, 'u:') ? substr((string) $cart->owner_key, 2) : '';
    }

    public function resolveCart(Request $request): CustomerCart
    {
        $storeId = (string) $request->header('X-Store-Id');
        $user = $request->user();
        $ownerKey = $user ? 'u:'.$user->id : 'd:'.($request->header('X-Device-Id') ?: 'guest');

        return CustomerCart::query()->firstOrCreate(
            ['owner_key' => $ownerKey, 'store_id' => $storeId],
            ['version' => 1, 'tip' => 0]
        );
    }

    public function activeListingForVariant(ProductVariant $variant): ?Listing
    {
        $product = $variant->product;
        if (! $product || $product->qc_status !== ProductQcStatus::Approved || $variant->qc_status !== VariantQcStatus::Approved) {
            return null;
        }

        return Listing::query()
            ->where('product_variant_id', $variant->id)
            ->where('status', ListingStatus::Active)
            ->declarationsMet()
            ->whereHas('sellerProfile', fn (Builder $seller) => $seller->where('status', SellerStatus::Approved))
            ->orderBy('selling_price')
            ->first();
    }

    public function serializeCart(CustomerCart $cart): array
    {
        $cart->load([
            'items.variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
        ]);

        $items = [];
        $unavailableItems = [];
        $itemsTotal = 0;
        $itemsMrp = 0;
        $itemCount = 0;

        foreach ($cart->items as $row) {
            $variant = $row->variant;
            $product = $variant->product;
            $listing = $this->activeListingForVariant($variant);
            if (! $listing) {
                continue;
            }

            $vData = $this->serializeVariant($product, $variant, $listing);
            $photo = $product->images->firstWhere('is_primary', true) ?? $product->images->first();
            $imgUrl = $photo?->url() ?? asset('catalog-placeholder.png');
            $thumbUrl = $photo?->url(320) ?? $imgUrl;

            $entry = [
                'product' => [
                    'id' => (string) $product->id,
                    'name' => $product->title,
                    'image' => ['url' => $imgUrl, 'thumbUrl' => $thumbUrl, 'alt' => $product->title],
                ],
                'variant' => $vData,
                'qty' => $row->qty,
                'lineTotal' => $vData['price'] * $row->qty,
                'lineMrp' => $vData['mrp'] * $row->qty,
            ];

            if ($vData['inStock'] && $row->qty <= $vData['maxQty']) {
                $items[] = $entry;
                $itemsTotal += $entry['lineTotal'];
                $itemsMrp += $entry['lineMrp'];
                $itemCount += $row->qty;
            } else {
                $unavailableItems[] = $entry;
            }
        }

        $this->lastCouponEvaluation = null;
        $coupon = null;
        $nudges = [];
        if ($cart->coupon_code !== null && $items !== []) {
            $evaluation = $this->couponEvaluator->evaluate($this->couponContext($cart), (string) $cart->coupon_code);
            if ($evaluation->isValid && $evaluation->totalDiscount > 0) {
                $this->lastCouponEvaluation = $evaluation;
                $coupon = [
                    'code' => (string) $evaluation->couponCode,
                    'title' => (string) (Coupon::query()->whereKey($evaluation->couponId)->value('name') ?? $evaluation->couponCode),
                    'discount' => min($evaluation->totalDiscount, $itemsTotal),
                ];
            } else {
                $nudges[] = "Coupon {$cart->coupon_code} no longer applies: ".($evaluation->message ?? 'the cart changed.');
            }
        }

        $bill = $this->buildBill($itemsTotal, $itemsMrp, $cart->tip, $items !== [], $coupon);
        if ($items !== [] && $itemsTotal < self::SMALL_CART_BELOW) {
            $nudges[] = 'Add '.$this->rupees(self::SMALL_CART_BELOW - $itemsTotal).' more to skip the '.$this->rupees(self::SMALL_CART_FEE).' small-cart fee';
        } elseif ($items !== [] && $itemsTotal < self::FREE_DELIVERY_FROM) {
            $nudges[] = 'Add '.$this->rupees(self::FREE_DELIVERY_FROM - $itemsTotal).' more for free delivery';
        }

        $blockReason = null;
        if ($items === []) {
            $blockReason = 'Your cart is empty';
        } elseif ($unavailableItems !== []) {
            $blockReason = 'Remove the items that are no longer available';
        }

        $selectedAddress = $cart->address_id
            ? CustomerAddress::query()->find($cart->address_id)
            : null;

        return [
            'version' => (int) $cart->version,
            'storeId' => $cart->store_id,
            'items' => $items,
            'unavailableItems' => $unavailableItems,
            'itemCount' => $itemCount,
            'bill' => $bill,
            'coupon' => $coupon,
            'tip' => (int) $cart->tip,
            'tipOptions' => [2000, 3000, 5000],
            'address' => $selectedAddress ? AddressController::serialize($selectedAddress) : null,
            'etaMinutes' => 9,
            'nudges' => $nudges,
            'canCheckout' => $blockReason === null,
            'blockReason' => $blockReason,
        ];
    }

    /**
     * @param  array{code: string, title: string, discount: int}|null  $coupon
     */
    private function buildBill(int $itemsTotal, int $itemsMrp, int $tip, bool $hasItems, ?array $coupon = null): array
    {
        if (! $hasItems) {
            return ['lines' => [], 'itemsMrp' => 0, 'itemsTotal' => 0, 'totalSavings' => 0, 'grandTotal' => 0];
        }

        $freeDelivery = $itemsTotal >= self::FREE_DELIVERY_FROM;
        $lines = [
            ['code' => 'items', 'label' => 'Items total', 'amount' => $itemsTotal, 'waivedFrom' => null, 'info' => null],
            [
                'code' => 'delivery_fee',
                'label' => 'Delivery fee',
                'amount' => $freeDelivery ? 0 : self::DELIVERY_FEE,
                'waivedFrom' => $freeDelivery ? self::DELIVERY_FEE : null,
                'info' => 'Free on orders of '.$this->rupees(self::FREE_DELIVERY_FROM).' or more',
            ],
        ];

        if ($itemsTotal < self::SMALL_CART_BELOW) {
            $lines[] = [
                'code' => 'small_cart_fee',
                'label' => 'Small cart fee',
                'amount' => self::SMALL_CART_FEE,
                'waivedFrom' => null,
                'info' => 'For orders below '.$this->rupees(self::SMALL_CART_BELOW),
            ];
        }

        $lines[] = [
            'code' => 'handling_fee',
            'label' => 'Handling fee',
            'amount' => self::HANDLING_FEE,
            'waivedFrom' => null,
            'info' => 'Covers packing and store costs',
        ];

        if ($coupon !== null) {
            $lines[] = [
                'code' => 'coupon',
                'label' => 'Coupon '.$coupon['code'],
                'amount' => -$coupon['discount'],
                'waivedFrom' => null,
                'info' => $coupon['title'],
            ];
        }

        if ($tip > 0) {
            $lines[] = [
                'code' => 'tip',
                'label' => 'Rider tip',
                'amount' => $tip,
                'waivedFrom' => null,
                'info' => 'All of it goes to your rider',
            ];
        }

        $grandTotal = array_sum(array_column($lines, 'amount'));
        $totalSavings = max(0, $itemsMrp - $itemsTotal) + ($freeDelivery ? self::DELIVERY_FEE : 0) + ($coupon['discount'] ?? 0);

        return [
            'lines' => $lines,
            'itemsMrp' => $itemsMrp,
            'itemsTotal' => $itemsTotal,
            'totalSavings' => $totalSavings,
            'grandTotal' => $grandTotal,
        ];
    }

    private function serializeVariant(Product $product, ProductVariant $variant, Listing $listing): array
    {
        $quantity = $variant->net_quantity ?? $product->net_quantity;
        $unit = ($variant->net_quantity_unit ?? $product->net_quantity_unit)?->value;
        $supportedUnit = in_array($unit, ['g', 'kg', 'ml', 'l', 'pack'], true);

        return [
            'id' => (string) $variant->id,
            'label' => NetQuantityUnit::shopperLabel($quantity, $variant->net_quantity_unit ?? $product->net_quantity_unit) ?? '1 piece',
            'netQuantity' => $supportedUnit || $unit === 'count' ? (float) ($quantity ?? 1) : 1,
            'unit' => $supportedUnit ? $unit : 'pc',
            'mrp' => $listing->mrp,
            'price' => $listing->selling_price,
            'discountPercent' => $listing->mrp > 0 ? max(0, (int) round(100 * (1 - $listing->selling_price / $listing->mrp))) : 0,
            'inStock' => $listing->stock > 0,
            'maxQty' => $listing->maxPerOrder(),
            'lowStockQty' => $listing->stock > 0 && $listing->stock <= 3 ? $listing->stock : null,
        ];
    }

    private function rupees(int $paise): string
    {
        return '₹'.number_format($paise / 100, $paise % 100 === 0 ? 0 : 2);
    }

    private function requireStore(Request $request): ?JsonResponse
    {
        return filled($request->header('X-Store-Id')) ? null : $this->invalid(['X-Store-Id' => ['Select a delivery store.']]);
    }

    private function invalid(array $fields): JsonResponse
    {
        return response()->json(['error' => [
            'code' => 'validation_failed',
            'message' => 'Please check the highlighted fields.',
            'fields' => $fields,
        ]], 422);
    }
}
