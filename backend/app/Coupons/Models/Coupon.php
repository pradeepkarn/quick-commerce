<?php

namespace App\Coupons\Models;

use App\Coupons\Enums\CouponFundedBy;
use App\Coupons\Enums\CouponStatus;
use App\Coupons\Enums\DiscountType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property CouponStatus $status
 * @property DiscountType $discount_type
 * @property int $discount_value
 * @property int|null $max_discount
 * @property int $min_order_amount
 * @property CarbonInterface|null $starts_at
 * @property CarbonInterface|null $expires_at
 * @property int|null $usage_limit_total
 * @property int|null $usage_limit_per_user
 * @property int $usage_count
 * @property bool $first_order_only
 * @property bool $featured Promoted on the store (top bar and checkout hint) while it can be used
 * @property string|null $promo_text The bar's message, e.g. "10% off your first order"
 * @property CouponFundedBy $funded_by
 * @property int|null $seller_id
 * @property-read Collection<int, CouponScope> $scopes
 * @property-read Collection<int, CouponRedemption> $redemptions
 */
class Coupon extends Model
{
    public const FEATURED_CACHE_KEY = 'coupons.featured';

    protected $table = 'coupons';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => CouponStatus::class,
            'discount_type' => DiscountType::class,
            'discount_value' => 'integer',
            'max_discount' => 'integer',
            'min_order_amount' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'usage_limit_total' => 'integer',
            'usage_limit_per_user' => 'integer',
            'usage_count' => 'integer',
            'first_order_only' => 'boolean',
            'featured' => 'boolean',
            'funded_by' => CouponFundedBy::class,
            'seller_id' => 'integer',
        ];
    }

    /**
     * @return HasMany<CouponScope, $this>
     */
    public function scopes(): HasMany
    {
        return $this->hasMany(CouponScope::class, 'coupon_id');
    }

    /**
     * @return HasMany<CouponRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class, 'coupon_id');
    }

    /**
     * The coupon promoted on the store right now: featured, active, within its dates and not used up. Cached briefly
     * (cleared whenever a coupon is saved).
     */
    public static function featuredNow(): ?self
    {
        $id = Cache::remember(self::FEATURED_CACHE_KEY, 300, function () {
            return self::query()
                ->where('featured', true)
                ->where('status', CouponStatus::Active)
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->where(fn ($q) => $q->whereNull('usage_limit_total')->orWhereColumn('usage_count', '<', 'usage_limit_total'))
                ->latest('id')
                ->value('id') ?? 0;
        });

        return $id ? self::query()->whereKey((int) $id)->first() : null;
    }

    /**
     * What the store says about it: the admin's message, else one made from the discount ("10% off", "₹50 off").
     */
    public function storeMessage(): string
    {
        if (filled($this->promo_text)) {
            return (string) $this->promo_text;
        }

        $off = $this->discount_type === DiscountType::Percentage
            ? $this->discount_value.'% off'
            : '₹'.number_format($this->discount_value / 100).' off';
        $min = $this->min_order_amount > 0 ? ' on orders above ₹'.number_format($this->min_order_amount / 100) : '';

        return $off.($this->first_order_only ? ' your first order' : ' your order').$min;
    }

    public function hasRedemptions(): bool
    {
        return $this->redemptions()->exists();
    }

    protected static function booted(): void
    {
        // One coupon is promoted at a time: featuring this one stops featuring the others
        static::saved(function (Coupon $coupon) {
            if ($coupon->featured && ($coupon->wasRecentlyCreated || $coupon->wasChanged('featured'))) {
                self::query()->whereKeyNot($coupon->id)->where('featured', true)->update(['featured' => false]);
            }
            Cache::forget(self::FEATURED_CACHE_KEY);
        });
        static::deleted(fn () => Cache::forget(self::FEATURED_CACHE_KEY));

        static::saving(function (Coupon $coupon) {
            if ($coupon->funded_by === CouponFundedBy::Seller) {
                throw new \DomainException('Seller-funded coupons are not supported in this phase.');
            }
        });
    }
}
