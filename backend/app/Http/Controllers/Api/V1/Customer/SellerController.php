<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Catalog\Models\SellerProductDeclaration;
use App\Enums\BrandStatus;
use App\Enums\FoodMark;
use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Enums\VariantQcStatus;
use App\Models\Brand;
use App\Models\CustomerOrder;
use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\Vertical;
use App\Orders\Services\AppOrderDelivered;
use App\Services\ProductBuyBoxService;
use App\Services\UpidGenerator;
use App\Services\VariantKeyNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class SellerController
{
    public function dashboard(Request $request): JsonResponse
    {
        if ($error = $this->requireSeller($request)) {
            return $error;
        }

        /** @var SellerProfile $seller */
        $seller = $request->user()->sellerProfile;

        $activeListings = Listing::query()->where('seller_profile_id', $seller->id)->where('status', ListingStatus::Active)->count();
        $pausedListings = Listing::query()->where('seller_profile_id', $seller->id)->where('status', ListingStatus::Inactive)->whereNotNull('paused_at')->count();
        $lowStockCount = Listing::query()->where('seller_profile_id', $seller->id)->where('status', ListingStatus::Active)->whereBetween('stock', [1, 5])->count();
        $outOfStockCount = Listing::query()->where('seller_profile_id', $seller->id)->where('status', ListingStatus::Active)->where('stock', '<=', 0)->count();

        return response()->json([
            'data' => [
                'storeName' => (string) $seller->store_name,
                'activeListings' => $activeListings,
                'pausedListings' => $pausedListings,
                'lowStockCount' => $lowStockCount,
                'outOfStockCount' => $outOfStockCount,
                'appOrdersCount' => CustomerOrder::query()->count(),
            ],
        ]);
    }

    public function products(Request $request): JsonResponse
    {
        if ($error = $this->requireSeller($request)) {
            return $error;
        }

        /** @var SellerProfile $seller */
        $seller = $request->user()->sellerProfile;
        $q = trim((string) $request->query('q', ''));
        $filter = (string) $request->query('filter', 'all');
        $encoded = $request->query('cursor');
        $cursor = is_string($encoded) && strlen($encoded) <= 512 ? Cursor::fromEncoded($encoded) : null;

        $page = Listing::query()
            ->where('seller_profile_id', $seller->id)
            ->with([
                'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
            ])
            ->when($filter === 'active', fn (Builder $query) => $query->where('status', ListingStatus::Active))
            ->when($filter === 'low_stock', fn (Builder $query) => $query->where('status', ListingStatus::Active)->whereBetween('stock', [1, 5]))
            ->when($filter === 'out_of_stock', fn (Builder $query) => $query->where('status', ListingStatus::Active)->where('stock', '<=', 0))
            ->when($filter === 'paused', fn (Builder $query) => $query->where('status', ListingStatus::Inactive)->whereNotNull('paused_at'))
            ->when($q !== '', function (Builder $query) use ($q): void {
                $query->where(function (Builder $sub) use ($q): void {
                    $sub->where('sku', 'like', "%{$q}%")
                        ->orWhereHas('variant', fn (Builder $v) => $v->where('barcode', 'like', "%{$q}%"))
                        ->orWhereHas('variant.product', fn (Builder $p) => $p->where('title', 'like', "%{$q}%"));
                });
            })
            ->orderByDesc('id')
            ->cursorPaginate(24, ['*'], 'cursor', $cursor);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Listing $listing) => $this->serializeListing($listing))->values(),
            'nextCursor' => $page->nextCursor()?->encode(),
        ]);
    }

    public function barcode(Request $request, string $code): JsonResponse
    {
        if ($error = $this->requireSeller($request)) {
            return $error;
        }

        /** @var SellerProfile $seller */
        $seller = $request->user()->sellerProfile;
        $barcode = trim($code);

        $variant = ProductVariant::query()
            ->where('barcode', $barcode)
            ->with([
                'product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
            ])
            ->first();

        if (! $variant || ! $variant->product) {
            return response()->json([
                'data' => [
                    'barcode' => $barcode,
                    'listing' => null,
                    'catalogProduct' => null,
                ],
            ]);
        }

        $listing = Listing::query()
            ->where('seller_profile_id', $seller->id)
            ->where('product_variant_id', $variant->id)
            ->with([
                'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
            ])
            ->first();

        $product = $variant->product;
        $photo = $product->images->firstWhere('is_primary', true) ?? $product->images->first();
        $imgUrl = $photo?->url() ?? asset('catalog-placeholder.png');
        $thumbUrl = $photo?->url(320) ?? $imgUrl;

        return response()->json([
            'data' => [
                'barcode' => $barcode,
                'listing' => $listing ? $this->serializeListing($listing) : null,
                'catalogProduct' => $product->qc_status === ProductQcStatus::Approved
                    ? [
                        'productId' => (string) $product->id,
                        'variantId' => (string) $variant->id,
                        'title' => (string) $product->title,
                        'variantLabel' => NetQuantityUnit::shopperLabel($variant->net_quantity ?? $product->net_quantity, $variant->net_quantity_unit ?? $product->net_quantity_unit) ?? '1 piece',
                        'image' => ['url' => $imgUrl, 'thumbUrl' => $thumbUrl, 'alt' => (string) $product->title],
                    ]
                    : null,
            ],
        ]);
    }

    public function updateListing(Request $request, string $id): JsonResponse
    {
        if ($error = $this->requireSeller($request)) {
            return $error;
        }

        /** @var SellerProfile $seller */
        $seller = $request->user()->sellerProfile;
        $listing = ctype_digit($id)
            ? Listing::query()->where('seller_profile_id', $seller->id)->find((int) $id)
            : null;

        if (! $listing) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Listing not found.']], 404);
        }

        $validator = Validator::make($request->all(), [
            'mrp' => ['sometimes', 'integer', 'min:100'],
            'price' => ['sometimes', 'integer', 'min:100'],
            'stock' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'status' => ['sometimes', 'in:active,paused'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'Please check the highlighted fields.',
                    'fields' => $validator->errors()->toArray(),
                ],
            ], 422);
        }

        $nextMrp = $request->has('mrp') ? (int) $request->input('mrp') : $listing->mrp;
        $nextPrice = $request->has('price') ? (int) $request->input('price') : $listing->selling_price;
        if ($nextPrice > $nextMrp) {
            return response()->json([
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'Selling price cannot exceed MRP.',
                    'fields' => ['price' => ['Selling price cannot exceed MRP.']],
                ],
            ], 422);
        }

        DB::transaction(function () use ($request, $listing, $nextMrp, $nextPrice): void {
            $updates = [
                'mrp' => $nextMrp,
                'selling_price' => $nextPrice,
            ];
            if ($request->has('stock')) {
                $updates['stock'] = (int) $request->input('stock');
            }
            if ($request->has('status')) {
                $isPaused = $request->string('status')->toString() === 'paused';
                $updates['status'] = $isPaused ? ListingStatus::Inactive : ListingStatus::Active;
                $updates['paused_at'] = $isPaused ? now() : null;
            }
            $listing->update($updates);
        });

        $listing->load([
            'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
        ]);

        if ($listing->variant?->product) {
            app(ProductBuyBoxService::class)->refresh($listing->variant->product);
        }

        return response()->json(['data' => $this->serializeListing($listing)]);
    }

    private function serializeListing(Listing $listing): array
    {
        $variant = $listing->variant;
        $product = $variant->product;
        /** @var ProductImage|null $photo */
        $photo = $product->images->firstWhere('is_primary', true) ?? $product->images->first();
        $imgUrl = $photo?->url() ?? asset('catalog-placeholder.png');
        $thumbUrl = $photo?->url(320) ?? $imgUrl;

        return [
            'listingId' => (string) $listing->id,
            'productId' => (string) $product->id,
            'variantId' => (string) $variant->id,
            'title' => (string) $product->title,
            'variantLabel' => NetQuantityUnit::shopperLabel($variant->net_quantity ?? $product->net_quantity, $variant->net_quantity_unit ?? $product->net_quantity_unit) ?? '1 piece',
            'barcode' => $variant->barcode,
            'sku' => (string) $listing->sku,
            'image' => ['url' => $imgUrl, 'thumbUrl' => $thumbUrl, 'alt' => (string) $product->title],
            'mrp' => (int) $listing->mrp,
            'price' => (int) $listing->selling_price,
            'stock' => (int) $listing->stock,
            'status' => $listing->status === ListingStatus::Inactive && $listing->paused_at !== null
                ? 'paused'
                : $listing->status->value,
        ];
    }

    public function productTypes(Request $request): JsonResponse
    {
        if ($error = $this->requireSeller($request)) {
            return $error;
        }

        $verticals = Vertical::query()
            ->where('is_active', true)
            ->with('category')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Vertical $v) => [
                'id' => (string) $v->id,
                'name' => (string) $v->name,
                'slug' => (string) $v->slug,
                'categoryName' => (string) ($v->category?->name ?? 'General'),
                'requiresFssai' => (bool) $v->requires_fssai,
            ])
            ->values();

        return response()->json(['data' => $verticals]);
    }

    public function createProduct(Request $request): JsonResponse
    {
        if ($error = $this->requireSeller($request)) {
            return $error;
        }

        /** @var SellerProfile $seller */
        $seller = $request->user()->sellerProfile;

        $validator = Validator::make($request->all(), [
            'verticalId' => ['required', 'integer', 'exists:verticals,id'],
            'title' => ['required', 'string', 'min:2', 'max:180'],
            'brandName' => ['nullable', 'string', 'max:100'],
            'foodMark' => ['nullable', 'in:veg,non_veg,egg'],
            'barcode' => ['nullable', 'string', 'max:32'],
            'netQuantity' => ['required', 'numeric', 'gt:0'],
            'netQuantityUnit' => ['required', 'in:g,kg,ml,l,count,pack'],
            'mrp' => ['required', 'integer', 'min:100'],
            'price' => ['required', 'integer', 'min:100'],
            'stock' => ['required', 'integer', 'min:0', 'max:100000'],
            'maxPerOrder' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'Please check the highlighted fields.',
                    'fields' => $validator->errors()->toArray(),
                ],
            ], 422);
        }

        $mrp = (int) $request->input('mrp');
        $price = (int) $request->input('price');
        if ($price > $mrp) {
            return response()->json([
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'Selling price cannot exceed MRP.',
                    'fields' => ['price' => ['Selling price cannot exceed MRP.']],
                ],
            ], 422);
        }

        $vertical = Vertical::query()->findOrFail((int) $request->input('verticalId'));
        $unit = NetQuantityUnit::from($request->string('netQuantityUnit')->toString());
        $qty = (float) $request->input('netQuantity');
        $packLabel = NetQuantityUnit::shopperLabel($qty, $unit) ?? ($qty.' '.$unit->value);

        $listing = DB::transaction(function () use ($request, $seller, $vertical, $unit, $qty, $packLabel, $mrp, $price): Listing {
            $brandName = trim((string) $request->input('brandName', '')) ?: ($seller->store_name ?: 'Sprynt Fresh');
            $brand = Brand::query()->firstOrCreate(
                ['slug' => Str::slug($brandName)],
                ['name' => $brandName, 'status' => BrandStatus::Approved]
            );

            $title = trim($request->string('title')->toString());
            $slugBase = Str::slug($title) ?: 'product';
            $slug = Product::query()->where('slug', $slugBase)->exists()
                ? $slugBase.'-'.Str::lower(Str::random(4))
                : $slugBase;

            $foodMarkVal = $request->input('foodMark');
            $foodMark = is_string($foodMarkVal) && $foodMarkVal !== '' ? FoodMark::from($foodMarkVal) : null;

            $product = Product::query()->create([
                'vertical_id' => $vertical->id,
                'brand_id' => $brand->id,
                'title' => $title,
                'slug' => $slug,
                'description' => trim((string) $request->input('description', '')) ?: $title,
                'highlights' => [$packLabel, $vertical->name],
                'specs' => [],
                'food_mark' => $foodMark,
                'net_quantity' => $qty,
                'net_quantity_unit' => $unit,
                'qc_status' => ProductQcStatus::Approved,
            ]);

            ProductImage::query()->create([
                'product_id' => $product->id,
                'sort_order' => 1,
                'path' => 'products/grocery-fresh-vegetables.png',
                'is_primary' => true,
                'status' => ProductImageStatus::Live,
            ]);

            SellerProductDeclaration::query()->create([
                'seller_profile_id' => $seller->id,
                'product_id' => $product->id,
                'country_of_origin' => 'India',
                'manufacturer_name' => $brand->name,
                'manufacturer_address' => $seller->pickup_address_line1 ?: 'India',
                'consumer_care' => $seller->support_phone ?: ($seller->support_email ?: 'support@sprynt.in'),
                'fssai_licence' => $vertical->requires_fssai ? '11524001000123' : null,
                'declared_at' => now(),
            ]);

            $attrs = ['pack_size' => $packLabel];
            $variant = ProductVariant::query()->create([
                'product_id' => $product->id,
                'upid' => UpidGenerator::generate(),
                'variant_key' => VariantKeyNormalizer::normalize($attrs),
                'variant_attributes' => $attrs,
                'barcode' => trim((string) $request->input('barcode', '')) ?: null,
                'net_quantity' => $qty,
                'net_quantity_unit' => $unit,
                'weight' => 0.5,
                'dimensions' => ['length' => 15, 'width' => 12, 'height' => 8],
                'qc_status' => VariantQcStatus::Approved,
            ]);

            return Listing::query()->create([
                'seller_profile_id' => $seller->id,
                'product_variant_id' => $variant->id,
                'sku' => 'SPRYNT-M-'.$product->id.'-'.strtoupper(Str::random(4)),
                'mrp' => $mrp,
                'selling_price' => $price,
                'stock' => (int) $request->input('stock'),
                'max_per_order' => (int) $request->input('maxPerOrder', 8),
                'status' => ListingStatus::Active,
            ]);
        });

        $listing->load([
            'variant.product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
        ]);

        if ($listing->variant?->product) {
            app(ProductBuyBoxService::class)->refresh($listing->variant->product);
        }

        return response()->json(['data' => $this->serializeListing($listing)], 201);
    }

    public function orders(Request $request): JsonResponse
    {
        if ($error = $this->requireSeller($request)) {
            return $error;
        }

        $status = (string) $request->query('status', 'all');

        $orders = CustomerOrder::query()
            ->with(['user', 'items'])
            ->when($status !== 'all', fn (Builder $q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (CustomerOrder $order) => $this->serializeSellerOrder($order))
            ->values();

        return response()->json(['data' => $orders]);
    }

    public function advanceOrder(Request $request, string $id): JsonResponse
    {
        if ($error = $this->requireSeller($request)) {
            return $error;
        }

        $order = CustomerOrder::query()->with(['user', 'items'])->find($id);
        if (! $order) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Order not found.']], 404);
        }

        $flow = ['placed', 'accepted', 'picking', 'packed', 'rider_assigned', 'picked_up', 'delivered'];
        $labels = [
            'placed' => 'Order placed',
            'accepted' => 'Accepted',
            'picking' => 'Packing',
            'packed' => 'Packed',
            'rider_assigned' => 'Rider Assigned',
            'picked_up' => 'On the way',
            'arriving' => 'On the way',
            'delivered' => 'Delivered',
        ];

        if ($order->status === 'arriving') {
            $next = 'delivered';
        } else {
            $idx = array_search($order->status, $flow, true);
            if ($idx === false || $idx + 1 >= count($flow)) {
                return response()->json(['error' => ['code' => 'invalid_state', 'message' => 'Order cannot be advanced further.']], 409);
            }
            $next = $flow[$idx + 1];
        }
        $timeline = $order->timeline ?? [];
        $timeline[] = [
            'status' => $next,
            'label' => $labels[$next] ?? ucfirst($next),
            'at' => now()->toIso8601String(),
        ];

        $order->status = $next;
        $order->timeline = $timeline;
        if ($next === 'delivered') {
            $order->delivered_at = now();
            if ($order->payment_method === 'cod' && $order->payment_status === 'pending') {
                $order->payment_status = 'paid';
            }
        }
        $order->save();
        app(AppOrderDelivered::class)->handle($order);

        return response()->json(['data' => $this->serializeSellerOrder($order)]);
    }

    private function serializeSellerOrder(CustomerOrder $order): array
    {
        $flow = ['placed', 'accepted', 'picking', 'packed', 'rider_assigned', 'picked_up', 'delivered'];
        $labels = [
            'placed' => 'Placed',
            'accepted' => 'Accepted',
            'picking' => 'Packing',
            'packed' => 'Packed',
            'rider_assigned' => 'Rider Assigned',
            'picked_up' => 'On the way',
            'arriving' => 'On the way',
            'delivered' => 'Delivered',
            'cancelled' => 'Cancelled',
            'refunded' => 'Refunded',
        ];
        if ($order->status === 'arriving') {
            $nextStatus = 'delivered';
        } else {
            $idx = array_search($order->status, $flow, true);
            $nextStatus = ($idx !== false && $idx + 1 < count($flow)) ? $flow[$idx + 1] : null;
        }
        $addr = $order->address_snapshot ?? [];

        return [
            'id' => (string) $order->id,
            'orderNumber' => (string) $order->order_number,
            'status' => (string) $order->status,
            'statusLabel' => $labels[$order->status] ?? ucfirst($order->status),
            'nextStatus' => $nextStatus,
            'nextStatusLabel' => $nextStatus ? ($labels[$nextStatus] ?? ucfirst($nextStatus)) : null,
            'paymentMethod' => (string) $order->payment_method,
            'paymentStatus' => (string) $order->payment_status,
            'grandTotal' => (int) $order->grand_total,
            'itemCount' => (int) $order->item_count,
            'customerName' => (string) ($addr['receiverName'] ?? $order->user?->name ?? 'Customer'),
            'customerPhone' => (string) ($addr['receiverPhone'] ?? $order->user?->phone ?? ''),
            'addressLine' => trim(implode(', ', array_filter([$addr['houseDetails'] ?? '', $addr['area'] ?? '', $addr['city'] ?? '']))),
            'items' => $order->items->map(fn ($item) => [
                'name' => (string) ($item->product_snapshot['name'] ?? 'Item'),
                'variantLabel' => (string) ($item->variant_snapshot['label'] ?? ''),
                'qty' => (int) $item->qty,
                'lineTotal' => (int) $item->line_total,
            ])->values()->all(),
            'placedAt' => $order->created_at?->toIso8601String() ?? now()->toIso8601String(),
        ];
    }

    private function requireSeller(Request $request): ?JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user || ! $user->isSeller()) {
            return response()->json([
                'error' => [
                    'code' => 'forbidden',
                    'message' => 'Seller access is only available for approved seller accounts.',
                ],
            ], 403);
        }

        return null;
    }
}
