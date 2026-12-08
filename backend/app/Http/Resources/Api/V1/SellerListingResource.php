<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\ListingStatus;
use App\Enums\NetQuantityUnit;
use App\Enums\ProductQcStatus;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\ProductImage;
use App\Stores\Tenancy\MerchantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Listing */
class SellerListingResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $variant = $this->variant;
        $product = $variant->product;
        $merchantId = MerchantContext::access($request)?->merchant->id ?? $this->seller_profile_id;
        $isCreator = $product->created_by === $merchantId;
        /** @var ProductImage|null $photo */
        $photo = $product->images->firstWhere('is_primary', true) ?? $product->images->first();
        $imgUrl = $photo?->url() ?? asset('catalog-placeholder.png');
        $thumbUrl = $photo?->url(320) ?? $imgUrl;

        return [
            'listingId' => (string) $this->id,
            'productId' => (string) $product->id,
            'variantId' => (string) $variant->id,
            'title' => (string) $product->title,
            'variantLabel' => NetQuantityUnit::shopperLabel($variant->net_quantity ?? $product->net_quantity, $variant->net_quantity_unit ?? $product->net_quantity_unit) ?? '1 piece',
            'barcode' => $variant->barcode,
            'sku' => (string) $this->sku,
            'image' => ['url' => $imgUrl, 'thumbUrl' => $thumbUrl, 'alt' => (string) $product->title],
            'mrp' => (int) $this->mrp,
            'price' => (int) $this->selling_price,
            'stock' => (int) $this->stock,
            'status' => $this->status === ListingStatus::Inactive && $this->paused_at !== null
                ? 'paused'
                : $this->status->value,
            // On sale only once both the product and this variant pass QC
            'qcStatus' => $product->qc_status === ProductQcStatus::Approved ? $variant->qc_status->value : $product->qc_status->value,
            // While declarations are enforced, the merchant declares origin and licences (on the web) before it sells
            'needsDeclaration' => ! $this->resource->meetsDeclarationRule(),
            'canEdit' => $isCreator,
            'missingDetails' => $isCreator ? array_values($product->missingDeclarations()) : [],
            'note' => $this->note,
            'photos' => $this->photos->map(fn (ListingPhoto $p) => [
                'id' => (string) $p->id,
                'url' => (string) $p->url(),
                'thumbUrl' => (string) ($p->url(320) ?? $p->url()),
            ])->values()->all(),
        ];
    }
}
