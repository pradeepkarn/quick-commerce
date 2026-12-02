<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Catalog\Services\CatalogQueryService;
use App\Http\Requests\Api\V1\CatalogCategoryProductsRequest;
use App\Http\Requests\Api\V1\CatalogSearchRequest;
use App\Http\Requests\Api\V1\CatalogSuggestionsRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController
{
    public function __construct(
        private readonly CatalogQueryService $catalog,
    ) {}

    public function categories(Request $request): JsonResponse
    {
        $this->catalog->requireStore($request);

        return response()->json(['data' => $this->catalog->categoryTree()]);
    }

    public function categoryProducts(CatalogCategoryProductsRequest $request, string $id): JsonResponse
    {
        $this->catalog->requireStore($request);

        return response()->json($this->catalog->categoryProducts($id, $request->validated()));
    }

    public function search(CatalogSearchRequest $request): JsonResponse
    {
        $this->catalog->requireStore($request);

        return response()->json($this->catalog->searchProducts($request->validated()));
    }

    public function suggestions(CatalogSuggestionsRequest $request): JsonResponse
    {
        $this->catalog->requireStore($request);

        return response()->json(['data' => $this->catalog->suggestions((string) $request->query('q', ''))]);
    }

    public function trending(Request $request): JsonResponse
    {
        $this->catalog->requireStore($request);

        return response()->json(['data' => ['terms' => []]]);
    }

    public function home(Request $request): JsonResponse
    {
        $this->catalog->requireStore($request);

        return response()->json(['data' => $this->catalog->home()]);
    }

    public function collection(Request $request, string $id): JsonResponse
    {
        $this->catalog->requireStore($request);
        $cursor = $request->query('cursor');

        return response()->json($this->catalog->collection($id, is_string($cursor) ? $cursor : null));
    }

    public function product(Request $request, string $id): JsonResponse
    {
        $this->catalog->requireStore($request);

        return response()->json(['data' => $this->catalog->product($id)]);
    }
}
