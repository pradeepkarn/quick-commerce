<?php

namespace App\Models;

use App\Catalog\Services\DeclarationService;
use App\Enums\ListingStatus;
use App\Enums\SellerStatus;
use App\Enums\VariantQcStatus;
use App\Services\ProductBuyBoxService;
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
 * @property int $product_variant_id
 * @property string $sku
 * @property int $mrp In paise
 * @property int $selling_price In paise
 * @property int|null $price_shipping_paise the shipping built into this price (Khilauna's part, settlement pricing)
 * @property int|null $settlement_paise what the seller gets per unit at this price (settlement pricing, docs/prompts/settlement-pricing.md)
 * @property int $stock
 * @property ListingStatus $status
 * @property Carbon|null $paused_at When the seller paused it (only seller pauses have a date)
 * @property Carbon|null $deleted_at
 * @property SellerProfile $sellerProfile
 * @property ProductVariant $variant
 */
class Listing extends Model
{
    /** @use HasFactory<ListingFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $fillable = [
        'seller_profile_id',
        'product_variant_id',
        'sku',
        'mrp',
        'selling_price',
        'stock',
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
            'status' => ListingStatus::class,
            'paused_at' => 'datetime',
            'settlement_paise' => 'integer',
            'price_shipping_paise' => 'integer',
        ];
    }

    /**
     * How long a paused offer stays in the Google Shopping feed (as out of stock) before it is dropped.
     */
    public const PAUSED_FEED_DAYS = 30;

    protected static function booted(): void
    {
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
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /**
     * @return HasMany<CartItem, $this>
     */
    public function cartItems(): HasMany
    {
        return $this->hasMany(CartItem::class);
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

    /**
     * Offers the seller paused within the last PAUSED_FEED_DAYS days (admin or import switch-offs have no date).
     *
     * @param  Builder<Listing>  $query
     */
    public function scopeRecentlyPaused(Builder $query): void
    {
        $query->where('status', ListingStatus::Inactive)
            ->whereNotNull('paused_at')
            ->where('paused_at', '>=', now()->subDays(self::PAUSED_FEED_DAYS));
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
     * Upsert helper: if an archived listing with this (seller, variant) or (seller, sku) exists,
     * restore it with updated values.
     *
     * @param  array{seller_profile_id: int, product_variant_id: int, sku: string, mrp: int, selling_price: int, stock: int, status?: ListingStatus, paused_at?: CarbonInterface|null}  $attributes
     */
    public static function createOrRestore(array $attributes): self
    {
        $existing = static::withTrashed()
            ->where('seller_profile_id', $attributes['seller_profile_id'])
            ->where(function ($q) use ($attributes) {
                $q->where('product_variant_id', $attributes['product_variant_id'])
                    ->orWhere('sku', $attributes['sku']);
            })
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
