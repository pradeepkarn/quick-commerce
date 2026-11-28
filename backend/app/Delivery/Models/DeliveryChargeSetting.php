<?php

namespace App\Delivery\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Single-row delivery charge settings, edited in admin (docs/prompts/delivery-charges.md). Money in paise.
 *
 * @property int $id
 * @property bool $enabled customers pay for delivery; off = every package ships free, as before
 * @property int $first_slab_grams
 * @property int $first_slab_paise a package up to first_slab_grams
 * @property int $second_slab_grams
 * @property int $second_slab_paise a package up to second_slab_grams
 * @property int $step_grams
 * @property int $step_paise each further step_grams (or part of it)
 * @property int|null $free_above_paise a package worth this much (after coupon) ships free; null = never free
 * @property int $free_up_to_grams the weight free delivery covers; heavier pays for the extra weight
 */
class DeliveryChargeSetting extends Model
{
    protected $table = 'delivery_charge_settings';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'enabled',
        'first_slab_grams',
        'first_slab_paise',
        'second_slab_grams',
        'second_slab_paise',
        'step_grams',
        'step_paise',
        'free_above_paise',
        'free_up_to_grams',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'enabled' => false,
        'first_slab_grams' => 500,
        'first_slab_paise' => 9900,
        'second_slab_grams' => 1000,
        'second_slab_paise' => 12900,
        'step_grams' => 500,
        'step_paise' => 4000,
        'free_above_paise' => 49900,
        'free_up_to_grams' => 1000,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'first_slab_grams' => 'integer',
            'first_slab_paise' => 'integer',
            'second_slab_grams' => 'integer',
            'second_slab_paise' => 'integer',
            'step_grams' => 'integer',
            'step_paise' => 'integer',
            'free_above_paise' => 'integer',
            'free_up_to_grams' => 'integer',
        ];
    }

    /** The saved settings, or the defaults (switched off) when none are saved yet. */
    public static function current(): self
    {
        return self::query()->first() ?? new self;
    }
}
