<?php

namespace App\Catalog\Services;

use App\Catalog\Models\CatalogueReport;
use App\Enums\CatalogueReportField;
use App\Enums\CatalogueReportStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Pagination\Cursor;

/**
 * "Something wrong?" (docs/prompts/catalogue-templates.md, T5): a store reports a wrong name, size, photo, barcode
 * or veg mark on a shared product; admin fixes the product once and every store benefits.
 */
class CatalogueReportService
{
    /** @param array{field: string, message: string, variantId?: string|null} $data */
    public function report(SellerProfile $seller, ?User $user, int $productId, array $data): CatalogueReport
    {
        $product = Product::query()->whereKey($productId)->where('qc_status', '!=', ProductQcStatus::Rejected)->first();
        if ($product === null) {
            throw new HttpResponseException(response()->json([
                'error' => ['code' => 'not_found', 'message' => 'Product not found.'],
            ], 404));
        }

        $variantId = isset($data['variantId']) && $data['variantId'] !== ''
            ? ProductVariant::query()->where('product_id', $product->id)->whereKey((int) $data['variantId'])->value('id')
            : null;
        $field = CatalogueReportField::from($data['field']);

        // One open report per store, product and thing: a second tap should not queue the same work twice
        $alreadyOpen = CatalogueReport::query()
            ->where('seller_profile_id', $seller->id)
            ->where('product_id', $product->id)
            ->where('field', $field)
            ->where('status', CatalogueReportStatus::Open)
            ->exists();
        if ($alreadyOpen) {
            throw new HttpResponseException(response()->json([
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'You already reported this. We will look at it soon.',
                    'fields' => ['field' => ['You already reported this. We will look at it soon.']],
                ],
            ], 422));
        }

        return CatalogueReport::query()->create([
            'product_id' => $product->id,
            'product_variant_id' => is_numeric($variantId) ? (int) $variantId : null,
            'seller_profile_id' => $seller->id,
            'user_id' => $user?->id,
            'field' => $field,
            'message' => trim($data['message']),
            'status' => CatalogueReportStatus::Open,
        ]);
    }

    /** @return array{data: list<array<string, mixed>>, nextCursor: string|null} */
    public function mine(SellerProfile $seller, ?string $encodedCursor): array
    {
        $cursor = is_string($encodedCursor) && strlen($encodedCursor) <= 512 ? Cursor::fromEncoded($encodedCursor) : null;
        $page = CatalogueReport::query()
            ->where('seller_profile_id', $seller->id)
            ->with([
                'variant',
                'product.images' => fn ($images) => $images->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingRemove]),
            ])
            ->orderByDesc('id')
            ->cursorPaginate(20, ['*'], 'cursor', $cursor);

        return [
            'data' => array_values($page->getCollection()->map(fn (CatalogueReport $r): array => $this->present($r))->all()),
            'nextCursor' => $page->nextCursor()?->encode(),
        ];
    }

    /** @return array<string, mixed> */
    public function present(CatalogueReport $report): array
    {
        $product = $report->product;
        /** @var ProductImage|null $photo */
        $photo = $product->images->firstWhere('is_primary', true) ?? $product->images->first();
        $imgUrl = $photo?->url() ?? asset('catalog-placeholder.png');
        $variant = $report->variant;

        return [
            'id' => (string) $report->id,
            'productId' => (string) $product->id,
            'productTitle' => (string) $product->title,
            'variantLabel' => $variant !== null
                ? NetQuantityUnit::shopperLabel($variant->net_quantity ?? $product->net_quantity, $variant->net_quantity_unit ?? $product->net_quantity_unit)
                : null,
            'image' => ['url' => $imgUrl, 'thumbUrl' => $photo?->url(320) ?? $imgUrl, 'alt' => (string) $product->title],
            'field' => $report->field->value,
            'message' => $report->message,
            'status' => $report->status->value,
            'adminNote' => $report->admin_note,
            'createdAt' => $report->created_at->toIso8601String(),
            'resolvedAt' => $report->resolved_at?->toIso8601String(),
        ];
    }
}
