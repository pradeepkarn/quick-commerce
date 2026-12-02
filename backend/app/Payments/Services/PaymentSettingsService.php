<?php

namespace App\Payments\Services;

use App\Models\Admin;
use App\Payments\Contracts\PaymentMethodAvailabilityInterface;
use App\Payments\DTOs\PaymentOptionDto;
use App\Payments\DTOs\PaymentSettingsDto;
use App\Payments\Enums\PaymentMethod;
use App\Payments\Enums\PaymentMode;
use App\Payments\Models\PaymentSetting;
use App\Services\AdminActivityLogger;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin payment settings (which methods customers may use) and the checkout rules that follow from them.
 */
class PaymentSettingsService implements PaymentMethodAvailabilityInterface
{
    public const CACHE_KEY = 'payments.settings';

    public const MAX_COD_LIMIT_RUPEES = 10_000_000;

    public function __construct(private readonly PaymentGatewayManager $gateways) {}

    public function get(): PaymentSettingsDto
    {
        /** @var array{cod_enabled: bool, cod_max_order_paise: int|null, online_enabled: bool, online_gateway: string|null, mode: string, pending_expiry_minutes: int, cancel_fee_enabled?: bool, cancel_free_minutes?: int, cancel_fee_percent?: float, cancel_fee_gst_percent?: float, hold_enabled?: bool, hold_capture_after_hours?: int, hold_gateway_expiry_minutes?: int}|null $row */
        $row = Cache::rememberForever(self::CACHE_KEY, function () {
            $setting = PaymentSetting::query()->first();
            if (! $setting) {
                return null;
            }

            return [
                'cod_enabled' => $setting->cod_enabled,
                'cod_max_order_paise' => $setting->cod_max_order_paise,
                'online_enabled' => $setting->online_enabled,
                'online_gateway' => $setting->online_gateway,
                'mode' => $setting->mode->value,
                'pending_expiry_minutes' => $setting->pending_expiry_minutes,
                'cancel_fee_enabled' => $setting->cancel_fee_enabled,
                'cancel_free_minutes' => $setting->cancel_free_minutes,
                'cancel_fee_percent' => (float) $setting->cancel_fee_percent,
                'cancel_fee_gst_percent' => (float) $setting->cancel_fee_gst_percent,
                'hold_enabled' => $setting->hold_enabled,
                'hold_capture_after_hours' => $setting->hold_capture_after_hours,
                'hold_gateway_expiry_minutes' => $setting->hold_gateway_expiry_minutes,
            ];
        });

        if ($row === null) {
            return new PaymentSettingsDto;
        }

        return new PaymentSettingsDto(
            codEnabled: $row['cod_enabled'],
            codMaxOrderPaise: $row['cod_max_order_paise'],
            onlineEnabled: $row['online_enabled'],
            onlineGateway: $row['online_gateway'],
            mode: PaymentMode::from($row['mode']),
            pendingExpiryMinutes: $row['pending_expiry_minutes'],
            // Rows cached before these settings existed fall back to the defaults (switched off)
            cancelFeeEnabled: $row['cancel_fee_enabled'] ?? false,
            cancelFreeMinutes: $row['cancel_free_minutes'] ?? 60,
            cancelFeePercent: $row['cancel_fee_percent'] ?? 2.0,
            cancelFeeGstPercent: $row['cancel_fee_gst_percent'] ?? 18.0,
            holdEnabled: $row['hold_enabled'] ?? false,
            holdCaptureAfterHours: $row['hold_capture_after_hours'] ?? 72,
            holdGatewayExpiryMinutes: $row['hold_gateway_expiry_minutes'] ?? 5760,
        );
    }

    /**
     * Hold, then capture (docs/prompts/hold-capture.md), saved on its own. The gateway's hold must outlast "capture
     * anyway after" by at least 6 hours, so the money is captured before the gateway gives it back.
     *
     * @param  array<string, mixed>  $data  hold_enabled, hold_capture_after_hours, hold_gateway_expiry_minutes
     *
     * @throws ValidationException
     */
    public function updateHold(array $data, Admin $admin): PaymentSettingsDto
    {
        $validator = Validator::make($data, [
            'hold_enabled' => ['required', 'boolean'],
            'hold_capture_after_hours' => ['required', 'integer', 'min:1', 'max:720'],
            'hold_gateway_expiry_minutes' => ['required', 'integer', 'min:60', 'max:43200'],
        ]);
        $validator->after(function ($validator) use ($data) {
            if ($validator->errors()->isEmpty() && (int) $data['hold_capture_after_hours'] * 60 + 360 > (int) $data['hold_gateway_expiry_minutes']) {
                $validator->errors()->add('hold_gateway_expiry_minutes', 'The gateway hold must be at least 6 hours longer than "capture anyway after".');
            }
        });
        $validated = $validator->validate();

        $setting = PaymentSetting::query()->firstOrNew();
        $setting->fill([
            'hold_enabled' => (bool) $validated['hold_enabled'],
            'hold_capture_after_hours' => (int) $validated['hold_capture_after_hours'],
            'hold_gateway_expiry_minutes' => (int) $validated['hold_gateway_expiry_minutes'],
        ])->save();
        Cache::forget(self::CACHE_KEY);

        AdminActivityLogger::log('payments.hold_capture_updated', $setting, [
            'hold_enabled' => $setting->hold_enabled,
            'hold_capture_after_hours' => $setting->hold_capture_after_hours,
            'hold_gateway_expiry_minutes' => $setting->hold_gateway_expiry_minutes,
        ], $admin);

        return $this->get();
    }

    /**
     * The cancellation fee after a free window (docs/prompts/cancellation-fee.md), saved on its own.
     *
     * @param  array<string, mixed>  $data  cancel_fee_enabled, cancel_free_minutes, cancel_fee_percent, cancel_fee_gst_percent
     *
     * @throws ValidationException
     */
    public function updateCancellation(array $data, Admin $admin): PaymentSettingsDto
    {
        $validated = Validator::make($data, [
            'cancel_fee_enabled' => ['required', 'boolean'],
            'cancel_free_minutes' => ['required', 'integer', 'min:0', 'max:10080'],
            'cancel_fee_percent' => ['required', 'numeric', 'min:0', 'max:10'],
            'cancel_fee_gst_percent' => ['required', 'numeric', 'min:0', 'max:28'],
        ], [
            'cancel_free_minutes.max' => 'The free window can be at most 7 days (10080 minutes).',
        ])->validate();

        $setting = PaymentSetting::query()->firstOrNew();
        $setting->fill([
            'cancel_fee_enabled' => (bool) $validated['cancel_fee_enabled'],
            'cancel_free_minutes' => (int) $validated['cancel_free_minutes'],
            'cancel_fee_percent' => (string) (float) $validated['cancel_fee_percent'],
            'cancel_fee_gst_percent' => (string) (float) $validated['cancel_fee_gst_percent'],
        ])->save();
        Cache::forget(self::CACHE_KEY);

        AdminActivityLogger::log('payments.cancellation_fee_updated', $setting, [
            'cancel_fee_enabled' => $setting->cancel_fee_enabled,
            'cancel_free_minutes' => $setting->cancel_free_minutes,
            'cancel_fee_percent' => $setting->cancel_fee_percent,
            'cancel_fee_gst_percent' => $setting->cancel_fee_gst_percent,
        ], $admin);

        return $this->get();
    }

    /**
     * @param  array<string, mixed>  $data  cod_enabled, cod_max_order_rupees (blank = no limit), online_enabled, online_gateway, mode, pending_expiry_minutes
     *
     * @throws ValidationException
     */
    public function update(array $data, Admin $admin): PaymentSettingsDto
    {
        $onlineCodes = array_map(fn ($gateway) => $gateway->code(), $this->gateways->online());

        $validator = Validator::make($data, [
            'cod_enabled' => ['required', 'boolean'],
            'cod_max_order_rupees' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_COD_LIMIT_RUPEES],
            'online_enabled' => ['required', 'boolean'],
            'online_gateway' => ['nullable', 'required_if_accepted:online_enabled', Rule::in($onlineCodes)],
            'mode' => ['required', Rule::enum(PaymentMode::class)],
            'pending_expiry_minutes' => ['required', 'integer', 'min:10', 'max:1440'],
        ], [
            'cod_max_order_rupees.integer' => 'Enter the limit in whole rupees, or leave it blank for no limit.',
            'online_gateway.required_if_accepted' => 'Choose which gateway takes online payments.',
            'online_gateway.in' => 'That gateway is not installed.',
            'pending_expiry_minutes.min' => 'Give customers at least 10 minutes to pay.',
            'pending_expiry_minutes.max' => 'Unpaid orders can be held for at most 24 hours (1440 minutes).',
        ]);

        $validator->after(function ($validator) use ($data) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $codOn = filter_var($data['cod_enabled'], FILTER_VALIDATE_BOOLEAN);
            $onlineOn = filter_var($data['online_enabled'], FILTER_VALIDATE_BOOLEAN);
            $mode = PaymentMode::from((string) $data['mode']);

            if (! $codOn && ! $onlineOn) {
                $validator->errors()->add('cod_enabled', 'Keep at least one payment method switched on.');
            }

            if ($mode === PaymentMode::Live && ! app()->isProduction()) {
                $validator->errors()->add('mode', 'Live mode can only be used on the live site. Use test mode here.');
            }

            if ($onlineOn && filled($data['online_gateway'] ?? null)) {
                $gateway = $this->gateways->get((string) $data['online_gateway']);
                if (! $gateway->isConfigured($mode)) {
                    $validator->errors()->add('online_enabled', "Add the {$gateway->label()} {$mode->value} keys to .env before switching online payments on.");
                }
            }
        });

        $validated = $validator->validate();

        $rupees = $validated['cod_max_order_rupees'] ?? null;
        $onlineOn = (bool) $validated['online_enabled'];

        $setting = PaymentSetting::query()->firstOrNew();
        $setting->fill([
            'cod_enabled' => (bool) $validated['cod_enabled'],
            'cod_max_order_paise' => $rupees === null ? null : (int) $rupees * 100,
            'online_enabled' => $onlineOn,
            'online_gateway' => $validated['online_gateway'] ?? null,
            'mode' => $validated['mode'],
            'pending_expiry_minutes' => (int) $validated['pending_expiry_minutes'],
        ])->save();
        Cache::forget(self::CACHE_KEY);

        AdminActivityLogger::log('payments.settings_updated', $setting, [
            'cod_enabled' => $setting->cod_enabled,
            'cod_max_order_paise' => $setting->cod_max_order_paise,
            'online_enabled' => $setting->online_enabled,
            'online_gateway' => $setting->online_gateway,
            'mode' => $setting->mode->value,
            'pending_expiry_minutes' => $setting->pending_expiry_minutes,
        ], $admin);

        return $this->get();
    }

    public function options(int $orderTotalPaise): array
    {
        $settings = $this->get();
        $options = [];

        if ($settings->onlineEnabled && $settings->onlineGateway !== null && $this->gateways->has($settings->onlineGateway)) {
            $gateway = $this->gateways->get($settings->onlineGateway);
            if ($gateway->isOnline() && $gateway->isConfigured($settings->mode)) {
                $options[] = new PaymentOptionDto($gateway->method(), $gateway->code(), 'Pay online', true);
            }
        }

        if ($settings->codEnabled) {
            $cod = $this->gateways->get('cod');
            $limit = $settings->codMaxOrderPaise;
            $overLimit = $limit !== null && $orderTotalPaise > $limit;

            $options[] = new PaymentOptionDto(
                method: $cod->method(),
                gateway: $cod->code(),
                label: $cod->label(),
                available: ! $overLimit,
                reason: $overLimit ? 'Cash on Delivery is available on orders up to ₹'.number_format(intdiv((int) $limit, 100)).'.' : null,
            );
        }

        return $options;
    }

    public function assertAllowed(PaymentMethod $method, int $orderTotalPaise): void
    {
        $byMethod = [];
        foreach ($this->options($orderTotalPaise) as $option) {
            $byMethod[$option->method->value] = $option;
        }

        $option = $byMethod[$method->value] ?? null;
        if ($option === null) {
            throw new DomainException("{$method->label()} is not available right now. Please choose another payment method.");
        }

        if (! $option->available) {
            throw new DomainException((string) $option->reason);
        }
    }
}
