<?php

namespace App\Http\Controllers\Api\V1\Seller;

use App\Catalog\Services\CatalogueReportService;
use App\Http\Requests\Api\V1\SellerReportCatalogueRequest;
use App\Models\SellerProfile;
use App\Models\User;
use App\Stores\Tenancy\MerchantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** "Something wrong?" reports on shared catalogue products (docs/prompts/catalogue-templates.md, T5). */
class CatalogueReportController
{
    public function __construct(private readonly CatalogueReportService $reports) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->reports->mine(
            $this->seller($request),
            is_string($c = $request->query('cursor')) ? $c : null,
        ));
    }

    public function store(SellerReportCatalogueRequest $request, string $productId): JsonResponse
    {
        $user = $request->user();
        /** @var array{field: string, message: string, variantId?: string|null} $data */
        $data = $request->validated();
        $report = $this->reports->report($this->seller($request), $user instanceof User ? $user : null, (int) $productId, $data);
        $report->load(['variant', 'product.images']);

        return response()->json(['data' => $this->reports->present($report)], 201);
    }

    private function seller(Request $request): SellerProfile
    {
        $merchant = MerchantContext::access($request)?->merchant;
        abort_unless($merchant !== null, 403);

        return $merchant;
    }
}
