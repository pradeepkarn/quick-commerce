<?php

namespace App\Makers\Models;

use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A handmade maker without GST who supplies Khilauna (docs/prompts/artisan-makers.md). A lead until admin activates
 * them; withdrawn when their consent is withdrawn.
 *
 * @property int $id
 * @property string $status lead | active | withdrawn
 * @property string $name
 * @property string|null $slug for the story page /makers/{slug}
 * @property string|null $group_name
 * @property string $mobile 10 digits
 * @property string|null $alt_mobile
 * @property string|null $email
 * @property string $craft
 * @property string|null $district
 * @property string $state
 * @property list<string>|null $photos paths on the private disk
 * @property string|null $tax_model unregistered_handmade | unregistered_local
 * @property bool $is_artisan
 * @property string|null $pan
 * @property string|null $udyam_number
 * @property string|null $bank_account_holder
 * @property string|null $bank_account_number
 * @property string|null $bank_ifsc
 * @property string|null $address
 * @property string|null $pincode
 * @property string|null $notes
 * @property string|null $story shown on the maker's page
 * @property string|null $story_photo public disk
 * @property string $source web_form | admin
 * @property int|null $created_by_admin_id
 * @property Carbon|null $activated_at
 * @property Carbon|null $withdrawn_at
 * @property Carbon|null $support_allowed_at A Super Admin put the account on the support allow-list; null = not on it
 * @property int|null $support_allowed_by_admin_id
 * @property Carbon|null $support_access_at When they allowed support to sign in (needed as well as the allow-list); null = not
 * @property Carbon|null $last_support_signin_at
 * @property int|null $last_support_admin_id
 * @property string|null $pin_hash A4a: their sign-in PIN, hashed (never stored as typed)
 * @property bool $pin_must_change true after admin sets a PIN: they choose their own on first sign-in
 * @property Carbon|null $pin_set_at signed-in phones sign out when this changes
 * @property int|null $pin_set_by_admin_id
 * @property int $pin_failed_attempts
 * @property Carbon|null $pin_locked_until
 * @property Carbon|null $last_signed_in_at
 * @property string|null $language hi | en, for their own pages
 * @property string|null $remember_token
 * @property string|null $pickup_name A5b: their pickup address (name on the parcel … courier phone)
 * @property string|null $pickup_address
 * @property string|null $pickup_landmark
 * @property string|null $pickup_city
 * @property string|null $pickup_district
 * @property string|null $pickup_state
 * @property string|null $pickup_pincode
 * @property string|null $pickup_phone 10 digits
 * @property Carbon|null $pickup_updated_at
 * @property bool $ships_from_own_address A5c: their products ship from their pickup address on the seller's behalf
 * @property int|null $seller_profile_id A5a: the seller account that sells their products (null = the default seller)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, MakerConsent> $consents
 * @property-read Collection<int, MakerListing> $makerListings
 */
class Maker extends Model implements AuthenticatableContract
{
    use Authenticatable;

    public const LEAD = 'lead';

    public const ACTIVE = 'active';

    public const WITHDRAWN = 'withdrawn';

    public const STATUSES = [self::LEAD => 'Lead', self::ACTIVE => 'Active', self::WITHDRAWN => 'Consent withdrawn'];

    /** How Khilauna buys from them (GST): see the spec's "Two settings per maker" */
    public const TAX_MODELS = [
        'unregistered_handmade' => 'No GST, handmade (any state; handicraft items only)',
        'unregistered_local' => 'No GST, same state (Haryana only; any item, BIS for factory toys)',
    ];

    /** Cleared when consent is withdrawn */
    public const PERSONAL_DETAILS = [
        'alt_mobile', 'email', 'district', 'photos', 'pan', 'udyam_number', 'bank_account_holder', 'bank_account_number',
        'bank_ifsc', 'address', 'pincode', 'notes', 'story', 'story_photo',
        'pickup_name', 'pickup_address', 'pickup_landmark', 'pickup_city', 'pickup_district', 'pickup_state',
        'pickup_pincode', 'pickup_phone', 'pickup_updated_at',
    ];

    /** A5b: the pickup address fields, as the maker (or admin) types them */
    public const PICKUP_FIELDS = ['pickup_name', 'pickup_address', 'pickup_landmark', 'pickup_city', 'pickup_district', 'pickup_state', 'pickup_pincode', 'pickup_phone'];

    protected $hidden = ['pin_hash', 'remember_token'];

    protected $fillable = [
        'status', 'name', 'slug', 'group_name', 'mobile', 'alt_mobile', 'email', 'craft', 'district', 'state', 'photos',
        'tax_model', 'is_artisan', 'pan', 'udyam_number', 'bank_account_holder', 'bank_account_number', 'bank_ifsc',
        'address', 'pincode', 'notes', 'story', 'story_photo', 'source', 'created_by_admin_id', 'activated_at', 'withdrawn_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'photos' => 'array',
            'is_artisan' => 'boolean',
            'pan' => 'encrypted',
            'udyam_number' => 'encrypted',
            'bank_account_holder' => 'encrypted',
            'bank_account_number' => 'encrypted',
            'bank_ifsc' => 'encrypted',
            'address' => 'encrypted',
            'pickup_address' => 'encrypted',
            'pickup_landmark' => 'encrypted',
            'pickup_phone' => 'encrypted',
            'pickup_updated_at' => 'datetime',
            'ships_from_own_address' => 'boolean',
            'activated_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'support_allowed_at' => 'datetime',
            'support_access_at' => 'datetime',
            'last_support_signin_at' => 'datetime',
            'pin_must_change' => 'boolean',
            'pin_set_at' => 'datetime',
            'pin_locked_until' => 'datetime',
            'last_signed_in_at' => 'datetime',
            'pin_failed_attempts' => 'integer',
        ];
    }

    /** The PIN is their password for the `maker` guard. */
    public function getAuthPasswordName(): string
    {
        return 'pin_hash';
    }

    /** A5a: the seller account that sells this maker's products: their own, else the default seller in Rates. */
    public function sellerProfileId(): ?int
    {
        return $this->seller_profile_id ?? MakerSetting::current()->house_seller_profile_id;
    }

    /** A5b: a complete pickup address is saved */
    public function hasPickupAddress(): bool
    {
        return filled($this->pickup_name) && filled($this->pickup_address) && filled($this->pickup_city)
            && filled($this->pickup_state) && filled($this->pickup_pincode) && filled($this->pickup_phone);
    }

    /** A5b: the pickup address on one line, as printed for the courier */
    public function pickupAddressLine(): string
    {
        return collect([$this->pickup_address, $this->pickup_landmark, $this->pickup_city, $this->pickup_district, $this->pickup_state, $this->pickup_pincode])
            ->filter()->implode(', ');
    }

    /** Only an active maker with a PIN set can sign in to their own page. */
    public function canSignIn(): bool
    {
        return $this->status === self::ACTIVE && filled($this->pin_hash);
    }

    /**
     * @return HasMany<MakerConsent, $this>
     */
    public function consents(): HasMany
    {
        return $this->hasMany(MakerConsent::class)->orderBy('id');
    }

    /**
     * @return HasMany<MakerListing, $this>
     */
    public function makerListings(): HasMany
    {
        return $this->hasMany(MakerListing::class);
    }

    /** A unique address for the maker's page, from their name (group name first). */
    public function ensureSlug(): string
    {
        if (filled($this->slug)) {
            return (string) $this->slug;
        }
        $base = Str::slug((string) ($this->group_name ?: $this->name)) ?: 'maker';
        $slug = $base;
        for ($i = 2; self::where('slug', $slug)->whereKeyNot($this->id)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }
        $this->forceFill(['slug' => $slug])->save();

        return $slug;
    }

    /** A mobile number as typed (spaces, +91, a leading 0) as its 10 digits; null when it is not an Indian mobile. */
    public static function normaliseMobile(?string $typed): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $typed) ?? '';
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return preg_match('/^[6-9]\d{9}$/', $digits) ? $digits : null;
    }

    /** Masked for people without makers.manage: the last few characters only. */
    public static function mask(?string $value, int $keep = 4): string
    {
        if (blank($value)) {
            return '—';
        }

        return str_repeat('•', max(2, Str::length((string) $value) - $keep)).Str::substr((string) $value, -$keep);
    }

    public function hasPaymentDetails(): bool
    {
        return filled($this->pan) && filled($this->bank_account_number) && filled($this->bank_ifsc) && filled($this->bank_account_holder);
    }
}
