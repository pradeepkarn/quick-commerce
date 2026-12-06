<?php

namespace App\Models;

use App\Enums\ListingStatus;
use App\Enums\SellerStatus;
use App\Services\ProductBuyBoxService;
use App\Stores\Tenancy\MerchantScope;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string|null $name
 * @property string|null $email
 * @property string|null $phone
 * @property Carbon|null $phone_verified_at
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property bool $must_change_password
 * @property bool $is_active
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $support_allowed_at A Super Admin put the account on the support allow-list; null = not on it
 * @property int|null $support_allowed_by_admin_id
 * @property Carbon|null $support_access_at When they allowed support to sign in (needed as well as the allow-list); null = not
 * @property Carbon|null $last_support_signin_at
 * @property int|null $last_support_admin_id
 * @property-read SellerProfile|null $sellerProfile
 */
#[Fillable(['name', 'email', 'phone', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'is_active' => 'boolean',
            'support_allowed_at' => 'datetime',
            'support_access_at' => 'datetime',
            'last_support_signin_at' => 'datetime',
        ];
    }

    /**
     * A verified mobile number counts as verified contact, so customers who signed in with an OTP pass the
     * "verified" middleware whether or not they gave an email (an email they add is still verified by its own link).
     */
    public function hasVerifiedEmail(): bool
    {
        return $this->email_verified_at !== null || $this->phone_verified_at !== null;
    }

    /**
     * Where to reach the customer, for screens that show who is signed in: email, else mobile number.
     */
    public function contactLabel(): string
    {
        return (string) ($this->email ?: ($this->phone ? '+91 '.$this->phone : ''));
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials((string) ($this->name ?? ''), true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }

    /**
     * @return HasOne<SellerProfile, $this>
     */
    public function sellerProfile(): HasOne
    {
        return $this->hasOne(SellerProfile::class);
    }

    /** @return HasOne<Rider, $this> */
    public function riderProfile(): HasOne
    {
        return $this->hasOne(Rider::class);
    }

    public function isRider(): bool
    {
        return (bool) ($this->riderProfile?->is_active);
    }

    /**
     * @return HasMany<CustomerAddress, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    /**
     * @return HasMany<CustomerOrder, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(CustomerOrder::class);
    }

    /**
     * The account for a mobile number an owner adds as staff or rider. A number new to us gets an account at once;
     * the person proves the number with the OTP when they first sign in. Null for a closed or anonymized account.
     */
    public static function findOrInviteByPhone(string $phone): ?self
    {
        $user = self::query()->where('phone', $phone)->first();
        if ($user !== null) {
            return $user->is_active && ! $user->isAnonymized() ? $user : null;
        }

        return self::query()->create(['name' => null, 'email' => null, 'phone' => $phone, 'password' => Str::random(64)]);
    }

    /**
     * Check if user has active/open orders preventing account deletion.
     */
    public function hasOpenOrders(): bool
    {
        return $this->orders()
            ->whereNotIn('status', ['delivered', 'cancelled', 'refunded'])
            ->exists();
    }

    /**
     * Determine if the user is an approved seller.
     */
    public function isSeller(): bool
    {
        return $this->sellerProfile?->status === SellerStatus::Approved;
    }

    /**
     * Check if user account has been anonymized.
     */
    public function isAnonymized(): bool
    {
        return $this->name === 'Deleted user' || str_starts_with($this->email, 'deleted+');
    }

    /**
     * Check if user has any historical orders as customer or seller.
     */
    public function hasAnyOrders(): bool
    {
        return $this->orders()->exists()
            || ($this->sellerProfile !== null && $this->sellerProfile->sellerOrders()->exists());
    }

    /**
     * Anonymize the user account and associated resources when orders exist.
     */
    public function anonymize(): void
    {
        if ($this->hasOpenOrders() || ($this->sellerProfile && $this->sellerProfile->hasOpenOrders())) {
            throw new \DomainException('Cannot delete account while you have active or undelivered orders (as customer or seller).');
        }

        DB::transaction(function () {
            // Delete customer addresses
            $this->addresses()->delete();

            // Delete their app carts (owner key "u:{id}", see the customer CartController)
            $cartIds = DB::table('customer_carts')->where('owner_key', 'u:'.$this->id)->pluck('id');
            DB::table('customer_cart_items')->whereIn('customer_cart_id', $cartIds)->delete();
            DB::table('customer_carts')->whereIn('id', $cartIds)->delete();

            // Scrub or delete seller profile
            if ($this->sellerProfile) {
                if ($this->sellerProfile->sellerOrders()->exists()) {
                    $this->sellerProfile->deleteFiles();

                    // Deactivate listings so they no longer appear on storefront
                    $this->sellerProfile->listings()->update(['status' => ListingStatus::Inactive]);
                    $this->sellerProfile->stores()->withoutGlobalScope(MerchantScope::class)
                        ->whereNull('archived_at')->update(['is_open' => false, 'archived_at' => now()]);

                    $this->sellerProfile->update([
                        'store_name' => 'Deleted seller',
                        'support_email' => "deleted+seller{$this->sellerProfile->id}@invalid",
                        'support_phone' => '0000000000',
                        'pan' => 'XXXXX0000X',
                        'gstin' => null,
                        'fssai_licence' => null,
                        'branding' => null,
                        'bank_account_holder' => 'Deleted Seller',
                        'bank_account_number' => '000000000000',
                        'ifsc' => 'XXXX0000000',
                        'status' => SellerStatus::Suspended,
                        'description' => null,
                        'logo_path' => null,
                        'banner_path' => null,
                        'pickup_address_line1' => 'Scrubbed',
                        'pickup_address_line2' => null,
                        'pickup_city' => 'Scrubbed',
                        'pickup_state' => 'Scrubbed',
                        'pickup_postal_code' => '000000',
                    ]);

                    // Refresh storefront buy boxes
                    $productIds = DB::table('listings')
                        ->join('product_variants', 'listings.product_variant_id', '=', 'product_variants.id')
                        ->where('listings.seller_profile_id', $this->sellerProfile->id)
                        ->pluck('product_variants.product_id')
                        ->unique();

                    $service = app(ProductBuyBoxService::class);
                    foreach ($productIds as $pId) {
                        $service->refresh($pId);
                    }
                } else {
                    $this->sellerProfile->delete();
                }
            }

            // Scrub user personal details
            $this->forceFill([
                'name' => 'Deleted user',
                'email' => "deleted+{$this->id}@invalid",
                'phone' => null,
                'password' => Hash::make(Str::random(40)),
                'remember_token' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'must_change_password' => false,
                'is_active' => false,
            ])->save();

            // Clear sessions
            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $this->id)->delete();
            }
        });
    }

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saved(function (User $user): void {
            if (! $user->wasRecentlyCreated && $user->wasChanged('password')) {
                DB::table('customer_welcome_tokens')
                    ->where('email', $user->email)
                    ->orWhere('email', $user->getOriginal('email'))
                    ->delete();
            }
        });

        static::deleting(function (User $user): void {
            if ($user->hasOpenOrders() || ($user->sellerProfile && $user->sellerProfile->hasOpenOrders())) {
                throw new \DomainException('Cannot delete customer account with active orders.');
            }

            if ($user->hasAnyOrders()) {
                throw new \DomainException('Cannot delete customer account with historical orders. Account must be anonymized.');
            }

            $user->sellerProfile?->delete();
        });
    }
}
