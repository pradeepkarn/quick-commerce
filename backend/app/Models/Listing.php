<?php

namespace App\Models;

use App\Billing\Enums\PlanLimit;
use App\Billing\Services\PlanLimits;
use App\Catalog\Services\DeclarationService;
use App\Enums\ListingStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Services\ProductBuyBoxService;
use App\Stores\Services\SellerStoreSelection;
use App\Stores\Tenancy\BelongsToMerchant;
use Carbon\CarbonInterface;
use Database\Factories\ListingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $seller_profile_id
 * @property string $store_id
 * @property string|null $shelf
 * @property string|null $note
 * @property int $product_variant_id
 * @property string $sku
 * @property int $mrp In paise
 * @property int $selling_price In paise
 * @property int|null $price_shipping_paise the shipping built into this price (Khilauna's part, settlement pricing)
 * @property int|null $settlement_paise what the seller gets per unit at this price (settlement pricing, docs/prompts/settlement-pricing.md)
 * @property int $stock
 * @property int|null $max_per_order Most one customer may buy of this size in one order; null = the store default
 * @property ListingStatus $status
 * @property Carbon|null $paused_at When the seller paused it (only seller pauses have a date)
 * @property Carbon|null $deleted_at
 * @property SellerProfile $sellerProfile
 * @property ProductVariant $variant
 */
class Listing extends Model
{
    use BelongsToMerchant;

    /** @use HasFactory<ListingFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $fillable = [
        'seller_profile_id',
        'store_id',
        'shelf',
        'note',
        'product_variant_id',
        'sku',
        'mrp',
        'selling_price',
        'stock',
        'max_per_order',
        'status',
        'paused_at',
        'settlement_paise',
        'price_shipping_paise',
    ];

    protected function casts(): array
    {
        return [
            'mrp' => 'integer',
            'selling_price' => 'integer',
            'stock' => 'integer',
            'max_per_order' => 'integer',
            'status' => ListingStatus::class,
            'paused_at' => 'datetime',
            'settlement_paise' => 'integer',
            'price_shipping_paise' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Listing $listing): void {
            $listing->store_id ??= app(SellerStoreSelection::class)->require($listing->seller_profile_id)->id;
        });
        // Plan limit: a listing that starts selling (new, reactivated or restored) needs room in the store's plan
        static::saving(function (Listing $listing): void {
            if ($listing->status === ListingStatus::Active && (! $listing->exists || $listing->isDirty('status') || $listing->isDirty('deleted_at'))) {
                app(PlanLimits::class)->assertCanAdd((int) $listing->seller_profile_id, PlanLimit::ListingsPerStore, $listing->store_id);
            }
        });
        // A pause date only belongs to a paused offer
        static::saving(function (Listing $listing) {
            if ($listing->status !== ListingStatus::Inactive) {
                $listing->paused_at = null;
            }
        });

        $refreshProductBuyBox = function (Listing $listing) {
            if ($listing->product_variant_id) {
                $productId = DB::table('product_variants')
                    ->where('id', $listing->product_variant_id)
                    ->value('product_id');
                if ($productId) {
                    app(ProductBuyBoxService::class)->refresh($productId);
                }
            }
        };

        static::saved($refreshProductBuyBox);
        static::deleted($refreshProductBuyBox);
        static::restored($refreshProductBuyBox);
    }

    /**
     * @return BelongsTo<SellerProfile, $this>
     */
    public function sellerProfile(): BelongsTo
    {
        return $this->belongsTo(SellerProfile::class);
    }

    /**
     * @return HasMany<ListingPhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(ListingPhoto::class)->whereNull('removed_at')->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Most one customer may buy of this size in one order: the listing's own limit, else the store default, and never
     * more than is in stock.
     */
    public function maxPerOrder(): int
    {
        $limit = $this->max_per_order ?? (int) config('catalog.max_per_order_default', 8);

        return max(0, min($limit, $this->stock));
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function mrpInRupees(): float
    {
        return $this->mrp / 100;
    }

    public function sellingPriceInRupees(): float
    {
        return $this->selling_price / 100;
    }

    /**
     * Listings that may be sold under the declarations rule: while it is enforced, only those whose seller has
     * declared the product.
     *
     * @param  Builder<Listing>  $query
     */
    public function scopeDeclarationsMet(Builder $query): void
    {
        if (! app(DeclarationService::class)->enforced()) {
            return;
        }

        $query->whereExists(fn (QueryBuilder $declared) => $declared->selectRaw('1')
            ->from('seller_product_declarations as declared')
            ->join('product_variants as declared_variants', 'declared_variants.product_id', '=', 'declared.product_id')
            ->join('products as declared_products', 'declared_products.id', '=', 'declared.product_id')
            ->join('verticals as declared_verticals', 'declared_verticals.id', '=', 'declared_products.vertical_id')
            ->whereColumn('declared_variants.id', 'listings.product_variant_id')
            ->whereColumn('declared.seller_profile_id', 'listings.seller_profile_id')
            ->where(fn (QueryBuilder $bis) => $bis->whereNotNull('declared.bis_licence')
                ->orWhere('declared_verticals.requires_bis', false)));
    }

    public function meetsDeclarationRule(): bool
    {
        return ! app(DeclarationService::class)->enforced()
            || self::query()->whereKey($this->id)->declarationsMet()->exists();
    }

    /**
     * A listing is publicly visible on a product page if and only if:
     * seller_profile is approved + variant is approved + listing is active + stock > 0.
     */
    public function isPubliclyVisible(): bool
    {
        if ($this->trashed()) {
            return false;
        }

        if ($this->status !== ListingStatus::Active || $this->stock <= 0) {
            return false;
        }

        $variant = $this->relationLoaded('variant') ? $this->variant : $this->variant()->first();
        if (! $variant || $variant->qc_status !== VariantQcStatus::Approved) {
            return false;
        }

        $seller = $this->relationLoaded('sellerProfile') ? $this->sellerProfile : $this->sellerProfile()->first();
        if (! $seller || $seller->status !== SellerStatus::Approved) {
            return false;
        }

        return $this->meetsDeclarationRule();
    }

    public function activate(): void
    {
        $this->update(['status' => ListingStatus::Active]);
    }

    public function deactivate(): void
    {
        $this->update(['status' => ListingStatus::Inactive]);
    }

    public function archive(): void
    {
        $this->update(['status' => ListingStatus::Archived]);
        $this->delete();
    }

    /**
     * Upsert helper: if an archived listing with this store and variant exists,
     * restore it with updated values.
     *
     * @param  array{seller_profile_id: int, store_id?: string, product_variant_id: int, sku: string, mrp: int, selling_price: int, stock: int, max_per_order?: int, status?: ListingStatus, paused_at?: CarbonInterface|null}  $attributes
     */
    public static function createOrRestore(array $attributes): self
    {
        $attributes['store_id'] ??= app(SellerStoreSelection::class)->require($attributes['seller_profile_id'])->id;
        $existing = static::withTrashed()
            ->where('store_id', $attributes['store_id'])
            ->where('product_variant_id', $attributes['product_variant_id'])
            ->first();

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }

            // Saved again while still paused: the pause keeps its first date
            if (($attributes['paused_at'] ?? null) !== null && $existing->status === ListingStatus::Inactive && $existing->paused_at !== null) {
                unset($attributes['paused_at']);
            }

            $existing->update($attributes);

            return $existing;
        }

        return static::create($attributes);
    }
}
