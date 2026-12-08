<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Catalog\Services\SellerCatalogService;
use App\Http\Requests\Api\V1\SellerAddListingRequest;
use App\Http\Requests\Api\V1\SellerCreateProductRequest;
use App\Http\Requests\Api\V1\SellerUpdateListingRequest;
use App\Http\Requests\Api\V1\SellerUpdateProductRequest;
use App\Http\Requests\Api\V1\SellerUploadListingPhotosRequest;
use App\Http\Resources\Api\V1\SellerListingResource;
use App\Http\Resources\Api\V1\SellerOrderResource;
use App\Http\Resources\Api\V1\SellerProductDetailResource;
use App\Models\SellerProfile;
use App\Orders\Exceptions\OrderTransitionException;
use App\Orders\Services\SellerOrderService;
use App\Stores\Enums\StorePermission;
use App\Stores\Services\SellerStoreSelection;
use App\Stores\Tenancy\MerchantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class SellerController
{
    public function __construct(
        private readonly SellerCatalogService $catalog,
        private readonly SellerOrderService $orders,
        private readonly SellerStoreSelection $stores,
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->dashboard($this->seller($request))]);
    }

    public function products(Request $request): JsonResponse
    {
        $page = $this->catalog->products(
            $this->seller($request),
            trim((string) $request->query('q', '')),
            (string) $request->query('filter', 'all'),
            is_string($request->query('cursor')) ? $request->query('cursor') : null,
        );

        return response()->json([
            'data' => SellerListingResource::collection($page->getCollection())->resolve(),
            'nextCursor' => $page->nextCursor()?->encode(),
        ]);
    }

    /** The shared catalogue to list from: search, brand and category filters, "in your store" marks. */
    public function catalogue(Request $request): JsonResponse
    {
        $id = fn (string $key): ?int => is_string($v = $request->query($key)) && preg_match('/^\d{1,18}$/', $v) ? (int) $v : null;

        return response()->json($this->catalog->catalogue(
            $this->seller($request),
            is_string($q = $request->query('q')) ? $q : '',
            $id('brandId'),
            $id('categoryId'),
            is_string($c = $request->query('cursor')) ? $c : null,
        ));
    }

    public function barcode(Request $request, string $code): JsonResponse
    {
        return response()->json(['data' => $this->catalog->barcode($this->seller($request), $code)]);
    }

    public function updateListing(SellerUpdateListingRequest $request, string $id): JsonResponse
    {
        $listing = $this->catalog->updateListing($this->seller($request), $id, $request->validated());

        return $listing
            ? (new SellerListingResource($listing))->response()
            : response()->json(['error' => ['code' => 'not_found', 'message' => 'Listing not found.']], 404);
    }

    public function uploadListingPhotos(SellerUploadListingPhotosRequest $request, string $id): JsonResponse
    {
        /** @var list<UploadedFile> $files */
        $files = array_values(array_filter((array) $request->file('photos'), fn ($f) => $f instanceof UploadedFile));

        return (new SellerListingResource($this->catalog->uploadListingPhotos($this->seller($request), $id, $files)))->response();
    }

    public function deleteListingPhoto(Request $request, string $id, string $photoId): JsonResponse
    {
        return (new SellerListingResource($this->catalog->deleteListingPhoto($this->seller($request), $id, $photoId)))->response();
    }

    public function productTypes(): JsonResponse
    {
        return response()->json(['data' => $this->catalog->productTypes()]);
    }

    public function addListing(SellerAddListingRequest $request): JsonResponse
    {
        /** @var array{variantId: string, mrp: int, price: int, stock: int, maxPerOrder?: int} $data */
        $data = $request->validated();

        return (new SellerListingResource($this->catalog->addListing($this->seller($request), $data)))->response()->setStatusCode(201);
    }

    public function createProduct(SellerCreateProductRequest $request): JsonResponse
    {
        /** @var list<UploadedFile> $files */
        $files = array_values(array_filter((array) $request->file('images'), fn ($f) => $f instanceof UploadedFile));
        $listing = $this->catalog->createProduct($this->seller($request), $request->validated(), $files);

        return (new SellerListingResource($listing))->response()->setStatusCode(201);
    }

    public function showProduct(Request $request, string $id): JsonResponse
    {
        return (new SellerProductDetailResource($this->catalog->showProduct($this->seller($request), (int) $id)))->response();
    }

    public function updateProduct(SellerUpdateProductRequest $request, string $id): JsonResponse
    {
        /** @var list<UploadedFile> $files */
        $files = array_values(array_filter((array) $request->file('newImages'), fn ($f) => $f instanceof UploadedFile));
        $product = $this->catalog->updateProduct($this->seller($request), (int) $id, $request->validated(), $files);

        return (new SellerProductDetailResource($product))->response();
    }

    public function orders(Request $request): JsonResponse
    {
        $merchant = $this->seller($request);
        $list = $this->orders->orders($merchant->id, $this->stores->require($merchant->id)->id, (string) $request->query('status', 'all'));

        return SellerOrderResource::collection($list)->response();
    }

    public function advanceOrder(Request $request, string $id): JsonResponse
    {
        try {
            $merchant = $this->seller($request);
            $mayAccept = MerchantContext::access($request)?->can(StorePermission::AcceptOrders) === true;
            $order = $this->orders->advanceOrder($merchant->id, $this->stores->require($merchant->id)->id, $id, $mayAccept);
        } catch (OrderTransitionException $e) {
            return response()->json(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->httpStatus);
        }

        return $order
            ? (new SellerOrderResource($order))->response()
            : response()->json(['error' => ['code' => 'not_found', 'message' => 'Order not found.']], 404);
    }

    /** The merchant this request works for: the owner's own, or the one whose store the staff member picked. */
    private function seller(Request $request): SellerProfile
    {
        $merchant = MerchantContext::access($request)?->merchant;
        abort_unless($merchant !== null, 403);

        return $merchant;
    }
}
