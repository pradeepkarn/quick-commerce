<?php

namespace App\Http\Controllers\Api\V1\Customer;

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

        return response()->json(['data' => []]);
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

        $bill = $this->buildBill($itemsTotal, $itemsMrp, $cart->tip, $items !== []);
        $nudges = [];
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
            'coupon' => null,
            'tip' => (int) $cart->tip,
            'tipOptions' => [2000, 3000, 5000],
            'address' => $selectedAddress ? AddressController::serialize($selectedAddress) : null,
            'etaMinutes' => 9,
            'nudges' => $nudges,
            'canCheckout' => $blockReason === null,
            'blockReason' => $blockReason,
        ];
    }

    private function buildBill(int $itemsTotal, int $itemsMrp, int $tip, bool $hasItems): array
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
        $totalSavings = max(0, $itemsMrp - $itemsTotal) + ($freeDelivery ? self::DELIVERY_FEE : 0);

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
            'label' => NetQuantityUnit::format($quantity, $variant->net_quantity_unit ?? $product->net_quantity_unit) ?? '1 piece',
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
