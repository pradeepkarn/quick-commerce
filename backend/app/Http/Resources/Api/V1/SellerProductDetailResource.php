<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\ProductImageStatus;
use App\Enums\ProductQcStatus;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Product */
class SellerProductDetailResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $pending = $this->qc_status === ProductQcStatus::Approved ? (array) $this->pending_changes : [];
        $brandId = $pending['brand_id'] ?? $this->brand_id;
        $brandName = $brandId === $this->brand_id
            ? $this->brand->name
            : (Brand::query()->whereKey($brandId)->value('name') ?? $this->brand->name);

        return [
            'id' => (string) $this->id,
            'title' => (string) ($pending['title'] ?? $this->title),
            'genericName' => (string) ($pending['generic_name'] ?? $this->generic_name ?? ''),
            'brandName' => (string) $brandName,
            'foodMark' => array_key_exists('food_mark', $pending) ? $pending['food_mark'] : $this->food_mark?->value,
            'netQuantity' => (float) ($pending['net_quantity'] ?? $this->net_quantity ?? 1),
            'netQuantityUnit' => (string) ($pending['net_quantity_unit'] ?? $this->net_quantity_unit->value),
            'description' => (string) ($pending['description'] ?? $this->description ?? ''),
            'qcStatus' => $this->qc_status->value,
            'editPending' => (bool) $this->edit_pending,
            'rejectionReason' => $this->qc_status === ProductQcStatus::Rejected ? $this->qc_notes : null,
            'editRejectedReason' => $this->edit_rejected_reason,
            'missingDetails' => array_values($this->resource->missingDeclarations()),
            'requiresFssai' => (bool) $this->vertical->requires_fssai,
            'images' => $this->images
                ->whereIn('status', [ProductImageStatus::Live, ProductImageStatus::PendingAdd, ProductImageStatus::PendingRemove])
                ->sortBy('sort_order')
                ->map(fn (ProductImage $img) => [
                    'id' => (string) $img->id,
                    'url' => $img->url(),
                    'thumbUrl' => $img->url(320),
                    'isPrimary' => (bool) $img->is_primary,
                    'status' => $img->status->value,
                ])
                ->values()
                ->all(),
        ];
    }
}
