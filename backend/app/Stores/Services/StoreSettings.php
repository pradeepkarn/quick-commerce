<?php

namespace App\Stores\Services;

use App\Stores\Enums\DeliveryMode;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class StoreSettings
{
    public const DELIVERY_FEE = 2500;

    public const FREE_DELIVERY_FROM = 19900;

    public const SMALL_CART_FEE = 2500;

    public const SMALL_CART_BELOW = 9900;

    public const HANDLING_FEE = 500;

    /**
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    public static function ownerFields(array $form): array
    {
        $data = Validator::make(['form' => $form], [
            'form.name' => ['required', 'string', 'max:150'],
            'form.address_line1' => ['required', 'string', 'max:255'],
            'form.address_line2' => ['nullable', 'string', 'max:255'],
            'form.city' => ['required', 'string', 'max:100'],
            'form.state' => ['required', 'string', 'max:100'],
            'form.postal_code' => ['required', 'regex:/^[1-9][0-9]{5}$/D'],
            'form.lat' => ['required', 'numeric', 'between:-90,90'],
            'form.lng' => ['required', 'numeric', 'between:-180,180'],
            'form.delivery_radius_m' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'form.avg_prep_minutes' => ['required', 'integer', 'min:0', 'max:65535'],
            'form.delivery_mode' => ['required', Rule::enum(DeliveryMode::class)],
            'form.is_open' => ['required', 'boolean'],
            'form.min_order_paise' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'form.hours' => ['present', 'array:'.implode(',', OpeningHours::DAYS)],
            'form.hours.*' => ['nullable', 'string', 'max:500'],
        ])->validate()['form'];

        $data['opening_hours'] = OpeningHours::fromForm($data['hours']);
        unset($data['hours']);
        if ($data['is_open'] && $data['opening_hours'] === []) {
            throw ValidationException::withMessages(['form.is_open' => 'Set opening hours before enabling orders.']);
        }

        return $data;
    }

    /** @return array<string, int> */
    public static function feeDefaults(): array
    {
        return [
            'delivery_fee_paise' => self::DELIVERY_FEE,
            'free_delivery_from_paise' => self::FREE_DELIVERY_FROM,
            'small_cart_fee_paise' => self::SMALL_CART_FEE,
            'small_cart_below_paise' => self::SMALL_CART_BELOW,
            'handling_fee_paise' => self::HANDLING_FEE,
        ];
    }

    /**
     * @param  array<string, mixed>  $fees
     * @return array<string, mixed>
     */
    public static function feeFields(array $fees): array
    {
        $amount = ['required', 'integer', 'min:0', 'max:4294967295'];
        $threshold = ['present', 'nullable', 'integer', 'min:0', 'max:4294967295'];

        return Validator::make(['fees' => $fees], [
            'fees.delivery_fee_paise' => $amount,
            'fees.free_delivery_from_paise' => $threshold,
            'fees.small_cart_fee_paise' => $amount,
            'fees.small_cart_below_paise' => $threshold,
            'fees.handling_fee_paise' => $amount,
        ])->validate()['fees'];
    }
}
