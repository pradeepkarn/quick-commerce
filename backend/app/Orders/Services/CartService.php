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
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CartService
{
    private const FREE_DELIVERY_FROM = 19900;

    private const DELIVERY_FEE = 2500;

    private const SMALL_CART_BELOW = 9900;

    private const SMALL_CART_FEE = 2500;

    private const HANDLING_FEE = 500;

    /** The coupon check from the last serializeCart() call, for placing the order (redeemed with the same numbers). */
    private ?CouponEvaluation $lastCouponEvaluation = null;

    public function __construct(
        private readonly CouponEvaluatorInterface $couponEvaluator,
    ) {}

    public function requireStoreId(Request $request): string
    {
        $storeId = (string) $request->header('X-Store-Id');
        if (! filled($storeId)) {
            $this->abortInvalid(['X-Store-Id' => ['Select a delivery store.']]);
        }

        return $storeId;
    }

    public function resolveCart(Request $request): CustomerCart
    {
        $storeId = $this->requireStoreId($request);
        $user = $request->user();
        $ownerKey = $user ? 'u:'.$user->id : 'd:'.($request->header('X-Device-Id') ?: 'guest');

        return CustomerCart::query()->firstOrCreate(
            ['owner_key' => $ownerKey, 'store_id' => $storeId],
            ['version' => 1, 'tip' => 0],
        );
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
            $listing = $this->activeListingForVariant($variant);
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
        DB::transaction(function () use ($order, $cart): void {
            /** @var CustomerCart $lockedCart */
            $lockedCart = CustomerCart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();

            foreach ($order->items as $item) {
                $variant = ProductVariant::query()->with('product')->find($item->product_variant_id);
                $listing = $variant ? $this->activeListingForVariant($variant) : null;
                if (! $listing || $listing->stock <= 0) {
                    continue;
                }

                $existing = CustomerCartItem::query()
                    ->where('customer_cart_id', $lockedCart->id)
                    ->where('product_variant_id', $variant->id)
                    ->first();

                $desired = ($existing->qty ?? 0) + $item->qty;
                $capped = min($desired, $listing->maxPerOrder(), $listing->stock);

                if ($capped > 0) {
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
        });

        $cart->refresh();

        return $this->serializeCart($cart);
    }

    public function lastCouponEvaluation(): ?CouponEvaluation
    {
        return $this->lastCouponEvaluation;
    }

    public function activeListingForVariant(ProductVariant $variant): ?Listing
    {
        $product = $variant->product;
        if ($product->qc_status !== ProductQcStatus::Approved || $variant->qc_status !== VariantQcStatus::Approved) {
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

    /** @return array<string, mixed> */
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

        $ownerKey = (string) $cart->owner_key;
        $ref = str_starts_with($ownerKey, 'u:') ? substr($ownerKey, 2) : '';

        return new CartContext(customerReference: $ref, lines: $lines);
    }

    /**
     * @param  array{code: string, title: string, discount: int}|null  $coupon
     * @return array<string, mixed>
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

    /** @return array<string, mixed> */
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
