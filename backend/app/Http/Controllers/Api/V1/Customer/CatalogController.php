<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Catalog\Services\CatalogQueryService;
use App\Http\Requests\Api\V1\CatalogCategoryProductsRequest;
use App\Http\Requests\Api\V1\CatalogSearchRequest;
use App\Http\Requests\Api\V1\CatalogSuggestionsRequest;
use App\Stores\Services\StoreAvailability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController
{
    public function __construct(
        private readonly CatalogQueryService $catalog,
        private readonly StoreAvailability $availability,
    ) {}

    public function categories(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->categoryTree($this->availability->selected($request)->id)]);
    }

    public function categoryProducts(CatalogCategoryProductsRequest $request, string $id): JsonResponse
    {
        return response()->json($this->catalog->categoryProducts($this->availability->selected($request)->id, $id, $request->validated()));
    }

    public function search(CatalogSearchRequest $request): JsonResponse
    {
        return response()->json($this->catalog->searchProducts($this->availability->selected($request)->id, $request->validated()));
    }

    public function suggestions(CatalogSuggestionsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->suggestions($this->availability->selected($request)->id, (string) $request->query('q', ''))]);
    }

    public function trending(Request $request): JsonResponse
    {
        $this->availability->selected($request);

        return response()->json(['data' => ['terms' => []]]);
    }

    public function home(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->home($this->availability->selected($request)->id)]);
    }

    public function collection(Request $request, string $id): JsonResponse
    {
        $cursor = $request->query('cursor');

        return response()->json($this->catalog->collection($this->availability->selected($request)->id, $id, is_string($cursor) ? $cursor : null));
    }

    public function product(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->catalog->product($this->availability->selected($request)->id, $id)]);
    }
}
