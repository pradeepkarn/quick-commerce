<?php

namespace App\Orders\Services;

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
use App\Http\Controllers\Api\V1\Customer\AddressController;
use App\Models\CustomerAddress;
use App\Models\CustomerCart;
use App\Models\CustomerCartItem;
use App\Models\CustomerOrder;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Stores\Services\StoreAvailability;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CartService
{
    /** The coupon check from the last serializeCart() call, for placing the order (redeemed with the same numbers). */
    private ?CouponEvaluation $lastCouponEvaluation = null;

    public function __construct(
        private readonly CouponEvaluatorInterface $couponEvaluator,
        private readonly StoreAvailability $availability,
    ) {}

    public function resolveCart(Request $request): CustomerCart
    {
        $store = $this->availability->selected($request);
        $user = $request->user();
        $deviceId = trim((string) $request->header('X-Device-Id'));
        if ($user === null && ($deviceId === '' || strlen($deviceId) > 126)) {
            $this->abortInvalid(['X-Device-Id' => ['A device identifier is required for a guest cart.']]);
        }
        $ownerKey = $user ? 'u:'.$user->id : 'd:'.$deviceId;

        return CustomerCart::query()->firstOrCreate(
            ['owner_key' => $ownerKey, 'store_id' => $store->id],
            ['merchant_id' => $store->merchant_id, 'version' => 1, 'tip' => 0],
        )->setRelation('store', $store);
    }

    /**
     * On sign-in, move this device's guest carts to the account so items added before signing in are not lost.
     * When the account already has a cart for the same store, the items are combined; an item in both keeps the
     * larger quantity, so nothing is doubled.
     */
    public function mergeGuestCarts(string $deviceId, User $user): void
    {
        $deviceId = trim($deviceId);
        if ($deviceId === '' || strlen($deviceId) > 126) {
            return;
        }

        $userKey = 'u:'.$user->id;
        DB::transaction(function () use ($deviceId, $userKey): void {
            $guestCarts = CustomerCart::query()->where('owner_key', 'd:'.$deviceId)->lockForUpdate()->get();
            foreach ($guestCarts as $guest) {
                $own = CustomerCart::query()
                    ->where('owner_key', $userKey)
                    ->where('store_id', $guest->store_id)
                    ->lockForUpdate()
                    ->first();

                if ($own === null) {
                    $guest->forceFill(['owner_key' => $userKey, 'version' => $guest->version + 1])->save();

                    continue;
                }

                foreach ($guest->items()->get() as $item) {
                    $existing = $own->items()->where('product_variant_id', $item->product_variant_id)->first();
                    if ($existing === null) {
                        $own->items()->create(['product_variant_id' => $item->product_variant_id, 'qty' => $item->qty]);
                    } elseif ($item->qty > $existing->qty) {
                        $existing->forceFill(['qty' => $item->qty])->save();
                    }
                }

                $own->forceFill(['version' => $own->version + 1])->save();
                $guest->delete();
            }
        });
    }

    /**
     * @param  Closure(CustomerCart): array<string, mixed>  $update
     * @return array<string, mixed>
     */
    public function mutate(Request $request, Closure $update): array
    {
        $cart = $this->resolveCart($request);

        return DB::transaction(fn () => $update(CustomerCart::query()->lockForUpdate()->findOrFail($cart->id)));
    }

    /** @return array<string, mixed> */
    public function setItem(CustomerCart $cart, string $variantId, int $qty): array
    {
        $variant = ctype_digit($variantId)
            ? ProductVariant::query()->with('product')->find((int) $variantId)
            : null;

        if (! $variant) {
            throw new HttpResponseException(response()->json(['error' => ['code' => 'not_found', 'message' => 'Product variant not found.']], 404));
        }

        if ($qty === 0) {
            CustomerCartItem::query()
                ->where('customer_cart_id', $cart->id)
                ->where('product_variant_id', $variant->id)
                ->delete();
        } else {
            $listing = $this->activeListingForVariant($variant, $cart->store_id);
            if (! $listing || $listing->stock <= 0) {
                throw new HttpResponseException(response()->json(['error' => ['code' => 'out_of_stock', 'message' => 'This item is out of stock.']], 409));
            }

            $maxQty = $listing->maxPerOrder();
            if ($qty > $maxQty) {
                $this->abortInvalid(['qty' => ["Maximum {$maxQty} allowed per order."]]);
            }

            CustomerCartItem::query()->updateOrCreate(
                [
                    'customer_cart_id' => $cart->id,
                    'product_variant_id' => $variant->id,
                ],
                ['qty' => $qty],
            );
        }

        $cart->increment('version');
        $cart->refresh();

        return $this->serializeCart($cart);
    }

    /** @return array<string, mixed> */
    public function clear(CustomerCart $cart): array
    {
        $cart->items()->delete();
        $cart->coupon_code = null;
        $cart->version++;
        $cart->save();

        return $this->serializeCart($cart);
    }

    /** @return array<string, mixed> */
    public function applyCoupon(CustomerCart $cart, string $rawCode): array
    {
        $code = strtoupper(trim($rawCode));
        $evaluation = $this->couponEvaluator->evaluate($this->couponContext($cart), $code);
        if (! $evaluation->isValid) {
            $this->abortInvalid(['code' => [$evaluation->message ?? 'This coupon cannot be used.']]);
        }

        $cart->coupon_code = $evaluation->couponCode ?? $code;
        $cart->version++;
        $cart->save();

        return $this->serializeCart($cart);
    }

    /** @return array<string, mixed> */
    public function removeCoupon(CustomerCart $cart): array
    {
        if ($cart->coupon_code !== null) {
            $cart->coupon_code = null;
            $cart->version++;
            $cart->save();
        }

        return $this->serializeCart($cart);
    }

    /** @return array<string, mixed> */
    public function setTip(CustomerCart $cart, int $tip): array
    {
        $cart->tip = $tip;
        $cart->version++;
        $cart->save();

        return $this->serializeCart($cart);
    }

    /** @return array<string, mixed> */
    public function setAddress(CustomerCart $cart, ?User $user, string $addressId): array
    {
        $address = ctype_digit($addressId)
            ? CustomerAddress::query()->where('user_id', $user?->id)->find((int) $addressId)
            : null;

        if (! $address) {
            throw new HttpResponseException(response()->json(['error' => ['code' => 'not_found', 'message' => 'Address not found.']], 404));
        }
        if (! $this->availability->covers($cart->store, $address->lat, $address->lng)) {
            $this->abortInvalid(['addressId' => ['This address is outside the selected store’s delivery area.']]);
        }

        $cart->address_id = $address->id;
        $cart->version++;
        $cart->save();

        return $this->serializeCart($cart);
    }

    /** @return list<array<string, mixed>> */
    public function coupons(CustomerCart $cart): array
    {
        $context = $this->couponContext($cart);
        $now = now();

        return array_values(Coupon::query()
            ->where('status', CouponStatus::Active)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(function (Coupon $coupon) use ($context): array {
                $evaluation = $this->couponEvaluator->evaluate($context, $coupon->code);

                return [
                    'code' => $coupon->code,
                    'title' => $coupon->name,
                    'description' => (string) ($coupon->description ?? ''),
                    'applicable' => $evaluation->isValid,
                    'reason' => $evaluation->isValid ? null : $evaluation->message,
                ];
            })
            ->all());
    }

    /** @return array<string, mixed> */
    public function reorder(CustomerCart $cart, CustomerOrder $order): array
    {
        $adjustments = DB::transaction(function () use ($order, $cart): array {
            /** @var CustomerCart $lockedCart */
            $lockedCart = CustomerCart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();

            $adjustments = [];
            foreach ($order->items as $item) {
                $variant = ProductVariant::query()->with('product')->find($item->product_variant_id);
                $listing = $variant ? $this->activeListingForVariant($variant, $lockedCart->store_id) : null;
                if (! $listing || $listing->stock <= 0) {
                    $adjustments[] = ['variantId' => (string) $item->product_variant_id, 'requestedQty' => $item->qty, 'addedQty' => 0];

                    continue;
                }

                $existing = CustomerCartItem::query()
                    ->where('customer_cart_id', $lockedCart->id)
                    ->where('product_variant_id', $variant->id)
                    ->first();

                $desired = ($existing->qty ?? 0) + $item->qty;
                $capped = min($desired, $listing->maxPerOrder(), $listing->stock);
                $added = max(0, $capped - ($existing->qty ?? 0));
                if ($added < $item->qty) {
                    $adjustments[] = ['variantId' => (string) $item->product_variant_id, 'requestedQty' => $item->qty, 'addedQty' => $added];
                }

                if ($added > 0) {
                    CustomerCartItem::query()->updateOrCreate(
                        [
                            'customer_cart_id' => $lockedCart->id,
                            'product_variant_id' => $variant->id,
                        ],
                        ['qty' => $capped],
                    );
                }
            }

            $lockedCart->version++;
            $lockedCart->save();

            return $adjustments;
        });

        $cart->refresh();

        return $this->serializeCart($cart) + ['reorderAdjustments' => $adjustments];
    }

    public function lastCouponEvaluation(): ?CouponEvaluation
    {
        return $this->lastCouponEvaluation;
    }

    public function activeListingForVariant(ProductVariant $variant, string $storeId): ?Listing
    {
        $product = $variant->product;
        if ($product->qc_status !== ProductQcStatus::Approved || $variant->qc_status !== VariantQcStatus::Approved) {
            return null;
        }

        return Listing::query()
            ->where('product_variant_id', $variant->id)
            ->where('store_id', $storeId)
            ->where('status', ListingStatus::Active)
            ->declarationsMet()
            ->whereHas('sellerProfile', fn (Builder $seller) => $seller->where('status', SellerStatus::Approved))
            ->orderBy('selling_price')
            ->first();
    }

    /** @return array<string, mixed> */
    public function serializeCart(CustomerCart $cart): array
    {
        $store = $cart->store;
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
            $listing = $this->activeListingForVariant($variant, $cart->store_id);

            $vData = $this->serializeVariant($product, $variant, $listing);
            /** @var ProductImage|null $photo */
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

        $bill = $this->buildBill($store, $itemsTotal, $itemsMrp, $cart->tip, $items !== [], $coupon);
        if ($items !== [] && $store->small_cart_below_paise !== null && $itemsTotal < $store->small_cart_below_paise && $store->small_cart_fee_paise > 0) {
            $nudges[] = 'Add '.$this->rupees($store->small_cart_below_paise - $itemsTotal).' more to skip the '.$this->rupees($store->small_cart_fee_paise).' small-cart fee';
        } elseif ($items !== [] && $store->free_delivery_from_paise !== null && $itemsTotal < $store->free_delivery_from_paise && $store->delivery_fee_paise > 0) {
            $nudges[] = 'Add '.$this->rupees($store->free_delivery_from_paise - $itemsTotal).' more for free delivery';
        }

        $blockReason = null;
        if ($items === []) {
            $blockReason = 'Your cart is empty';
        } elseif ($unavailableItems !== []) {
            $blockReason = 'Remove the items that are no longer available';
        } elseif (! $store->isOpenAt(now())) {
            $blockReason = 'The selected store is closed';
        } elseif ($itemsTotal < $store->min_order_paise) {
            $blockReason = 'Minimum order is '.$this->rupees($store->min_order_paise);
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
            'etaMinutes' => $store->isOpenAt(now()) ? $this->availability->eta($store, $selectedAddress?->lat !== null && $selectedAddress->lng !== null
                ? $this->availability->distance($store, $selectedAddress->lat, $selectedAddress->lng) : 0) : null,
            'nudges' => $nudges,
            'canCheckout' => $blockReason === null,
            'blockReason' => $blockReason,
        ];
    }

    private function couponContext(CustomerCart $cart): CartContext
    {
        $cart->load('items.variant.product.vertical');
        $lines = [];
        foreach ($cart->items as $row) {
            $variant = $row->variant;
            $listing = $this->activeListingForVariant($variant, $cart->store_id);
            if (! $listing || $listing->maxPerOrder() < $row->qty) {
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

        $ownerKey = (string) $cart->owner_key;
        $ref = str_starts_with($ownerKey, 'u:') ? substr($ownerKey, 2) : '';

        return new CartContext(customerReference: $ref, lines: $lines);
    }

    /**
     * @param  array{code: string, title: string, discount: int}|null  $coupon
     * @return array<string, mixed>
     */
    private function buildBill(Store $store, int $itemsTotal, int $itemsMrp, int $tip, bool $hasItems, ?array $coupon = null): array
    {
        if (! $hasItems) {
            return ['lines' => [], 'itemsMrp' => 0, 'itemsTotal' => 0, 'totalSavings' => 0, 'grandTotal' => 0];
        }

        $freeDelivery = $store->free_delivery_from_paise !== null && $itemsTotal >= $store->free_delivery_from_paise;
        $lines = [
            ['code' => 'items', 'label' => 'Items total', 'amount' => $itemsTotal, 'waivedFrom' => null, 'info' => null],
            [
                'code' => 'delivery_fee',
                'label' => 'Delivery fee',
                'amount' => $freeDelivery ? 0 : $store->delivery_fee_paise,
                'waivedFrom' => $freeDelivery ? $store->delivery_fee_paise : null,
                'info' => $store->free_delivery_from_paise === null ? null : 'Free on orders of '.$this->rupees($store->free_delivery_from_paise).' or more',
            ],
        ];

        if ($store->small_cart_below_paise !== null && $itemsTotal < $store->small_cart_below_paise) {
            $lines[] = [
                'code' => 'small_cart_fee',
                'label' => 'Small cart fee',
                'amount' => $store->small_cart_fee_paise,
                'waivedFrom' => null,
                'info' => 'For orders below '.$this->rupees($store->small_cart_below_paise),
            ];
        }

        $lines[] = [
            'code' => 'handling_fee',
            'label' => 'Handling fee',
            'amount' => $store->handling_fee_paise,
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
        $totalSavings = max(0, $itemsMrp - $itemsTotal) + ($freeDelivery ? $store->delivery_fee_paise : 0) + ($coupon['discount'] ?? 0);

        return [
            'lines' => $lines,
            'itemsMrp' => $itemsMrp,
            'itemsTotal' => $itemsTotal,
            'totalSavings' => $totalSavings,
            'grandTotal' => $grandTotal,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeVariant(Product $product, ProductVariant $variant, ?Listing $listing): array
    {
        $quantity = $variant->net_quantity ?? $product->net_quantity;
        $unit = ($variant->net_quantity_unit ?? $product->net_quantity_unit)?->value;
        $supportedUnit = in_array($unit, ['g', 'kg', 'ml', 'l', 'pack'], true);

        return [
            'id' => (string) $variant->id,
            'label' => NetQuantityUnit::shopperLabel($quantity, $variant->net_quantity_unit ?? $product->net_quantity_unit) ?? '1 piece',
            'netQuantity' => $supportedUnit || $unit === 'count' ? (float) ($quantity ?? 1) : 1,
            'unit' => $supportedUnit ? $unit : 'pc',
            'mrp' => $listing->mrp ?? 0,
            'price' => $listing->selling_price ?? 0,
            'discountPercent' => $listing && $listing->mrp > 0 ? max(0, (int) round(100 * (1 - $listing->selling_price / $listing->mrp))) : 0,
            'inStock' => $listing !== null && $listing->stock > 0,
            'maxQty' => $listing?->maxPerOrder() ?? 0,
            'lowStockQty' => $listing && $listing->stock > 0 && $listing->stock <= 3 ? $listing->stock : null,
        ];
    }

    private function rupees(int $paise): string
    {
        return '₹'.number_format($paise / 100, $paise % 100 === 0 ? 0 : 2);
    }

    /** @param array<string, list<string>> $fields */
    private function abortInvalid(array $fields): never
    {
        throw new HttpResponseException(response()->json([
            'error' => [
                'code' => 'validation_failed',
                'message' => 'Please check the highlighted fields.',
                'fields' => $fields,
            ],
        ], 422));
    }
}
