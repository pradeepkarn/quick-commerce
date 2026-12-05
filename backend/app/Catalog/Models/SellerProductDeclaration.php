<?php

namespace App\Catalog\Models;

use App\Enums\ListingStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Models\Listing;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Stores\Tenancy\BelongsToMerchant;
use Database\Factories\SellerProductDeclarationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a seller declares about a product they sell: country of origin, who made, packed and imported it, consumer
 * care and, for categories that need it, the BIS licence. One row per seller per product: two sellers of the same
 * catalog product can source it differently.
 *
 * @property int $id
 * @property int $seller_profile_id
 * @property int $product_id
 * @property string $country_of_origin
 * @property string $manufacturer_name
 * @property string $manufacturer_address
 * @property string|null $packer_name
 * @property string|null $packer_address
 * @property string|null $importer_name
 * @property string|null $importer_address
 * @property string $consumer_care
 * @property string|null $bis_licence
 * @property string|null $fssai_licence 14-digit FSSAI licence or registration number, for food types
 * @property Carbon $declared_at
 * @property SellerProfile $sellerProfile
 * @property Product $product
 */
class SellerProductDeclaration extends Model
{
    use BelongsToMerchant;

    /** @use HasFactory<SellerProductDeclarationFactory> */
    use HasFactory;

    protected $fillable = [
        'seller_profile_id',
        'product_id',
        'country_of_origin',
        'manufacturer_name',
        'manufacturer_address',
        'packer_name',
        'packer_address',
        'importer_name',
        'importer_address',
        'consumer_care',
        'bis_licence',
        'fssai_licence',
        'declared_at',
    ];

    protected function casts(): array
    {
        return [
            'declared_at' => 'datetime',
        ];
    }

    protected static function newFactory(): SellerProductDeclarationFactory
    {
        return SellerProductDeclarationFactory::new();
    }

    /**
     * Declarations whose seller is selling the product right now. A seller who stopped selling it leaves a row behind,
     * which must not put its country in the storefront's filter.
     *
     * @param  Builder<SellerProductDeclaration>  $query
     */
    public function scopeOnSale(Builder $query): void
    {
        $query->whereExists(
            Listing::query()
                ->selectRaw('1')
                ->where('status', ListingStatus::Active)
                ->declarationsMet()
                ->whereColumn('listings.seller_profile_id', 'seller_product_declarations.seller_profile_id')
                ->whereHas('sellerProfile', fn (Builder $seller) => $seller->where('status', SellerStatus::Approved))
                ->whereHas('variant', fn (Builder $variant) => $variant
                    ->where('qc_status', VariantQcStatus::Approved)
                    ->whereColumn('product_variants.product_id', 'seller_product_declarations.product_id'))
        );
    }

    /**
     * @return BelongsTo<SellerProfile, $this>
     */
    public function sellerProfile(): BelongsTo
    {
        return $this->belongsTo(SellerProfile::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
