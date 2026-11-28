<?php

namespace App\Makers\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How Khilauna works out what it pays a maker (docs/prompts/artisan-makers.md, A2). One row, edited in Admin → Makers →
 * Rates; until saved, the defaults the owner chose on 2026-11-20 apply (15% fee, 2% gateway, ₹70 up to 500 g, ₹110 up
 * to 1 kg).
 *
 * @property int $id
 * @property int|null $house_seller_profile_id the seller (Origin Items) whose listings makers supply
 * @property string $fee_percent
 * @property string $gateway_percent
 * @property string $gateway_gst_percent GST the gateway charges on its fee (18%)
 * @property list<array{up_to_grams: int, paise: int}>|null $shipping_slabs
 * @property int $extra_per_500g_paise
 * @property int $min_payout_paise
 * @property list<int>|null $handicraft_vertical_ids
 * @property bool $signup_open whether /sell-handmade takes sign-ups
 * @property string|null $signup_closed_message shown on /sell-handmade while it is closed
 */
class MakerSetting extends Model
{
    public const DEFAULT_SLABS = [['up_to_grams' => 500, 'paise' => 7000], ['up_to_grams' => 1000, 'paise' => 11000]];

    protected $fillable = [
        'house_seller_profile_id', 'fee_percent', 'gateway_percent', 'gateway_gst_percent', 'shipping_slabs', 'extra_per_500g_paise',
        'min_payout_paise', 'handicraft_vertical_ids', 'signup_open', 'signup_closed_message',
    ];

    protected $attributes = [
        'fee_percent' => '15.00',
        'gateway_percent' => '2.00',
        'gateway_gst_percent' => '18.00',
        'extra_per_500g_paise' => 4000,
        'min_payout_paise' => 5000,
        'signup_open' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fee_percent' => 'decimal:2',
            'gateway_percent' => 'decimal:2',
            'gateway_gst_percent' => 'decimal:2',
            'shipping_slabs' => 'array',
            'handicraft_vertical_ids' => 'array',
            'extra_per_500g_paise' => 'integer',
            'min_payout_paise' => 'integer',
            'house_seller_profile_id' => 'integer',
            'signup_open' => 'boolean',
        ];
    }

    public static function current(): self
    {
        return self::query()->first() ?? new self;
    }

    /** @return list<array{up_to_grams: int, paise: int}> smallest first */
    public function slabs(): array
    {
        $slabs = $this->shipping_slabs ?: self::DEFAULT_SLABS;
        usort($slabs, fn (array $a, array $b) => $a['up_to_grams'] <=> $b['up_to_grams']);

        return array_map(fn (array $s) => ['up_to_grams' => (int) $s['up_to_grams'], 'paise' => (int) $s['paise']], $slabs);
    }

    /** The message for a closed sign-up page, in the visitor's language. */
    public function closedMessage(string $language): string
    {
        if (filled($this->signup_closed_message)) {
            return (string) $this->signup_closed_message;
        }

        return $language === 'hi'
            ? 'अभी नए साइन-अप बंद हैं। कृपया बाद में फिर आएँ।'
            : 'Sign-ups are closed for now. Please come back later.';
    }

    public function isHandicraft(?int $verticalId): bool
    {
        return $verticalId !== null && in_array($verticalId, array_map('intval', (array) $this->handicraft_vertical_ids), true);
    }
}
