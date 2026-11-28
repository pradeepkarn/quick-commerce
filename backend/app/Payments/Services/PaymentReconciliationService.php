<?php

namespace App\Payments\Services;

use App\Payments\Contracts\OnlinePaymentGatewayInterface;
use App\Payments\Enums\PaymentAttemptStatus;
use App\Payments\Models\Payment;
use App\Payments\Models\PaymentReconciliation;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Checks one day's payments against the gateway's records:
 * - captured at the gateway but not here: synced into the order if we know the gateway order, else reported;
 * - captured here but not reported by the gateway: flagged for admin.
 */
class PaymentReconciliationService
{
    public const FLAG_NOT_AT_GATEWAY = 'not_at_gateway';

    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly PaymentSettingsService $settings,
        private readonly OnlinePaymentService $payments,
    ) {}

    /**
     * @param  CarbonInterface  $day  a calendar day in the display timezone
     *
     * @throws RuntimeException when no online gateway is set up or it cannot be reached
     */
    public function reconcile(CarbonInterface $day): PaymentReconciliation
    {
        $settings = $this->settings->get();
        $code = $settings->onlineGateway;
        if ($code === null || ! $this->gateways->has($code)) {
            throw new RuntimeException('No online payment gateway is set up.');
        }

        $gateway = $this->gateways->get($code);
        if (! $gateway instanceof OnlinePaymentGatewayInterface || ! $gateway->isConfigured($settings->mode)) {
            throw new RuntimeException("{$gateway->label()} keys are not set for {$settings->mode->value} mode.");
        }

        $timezone = (string) config('app.display_timezone', 'Asia/Kolkata');
        $from = $day->copy()->setTimezone($timezone)->startOfDay();
        $to = $from->copy()->endOfDay();

        $atGateway = array_values(array_filter(
            $gateway->listPayments($from, $to, $settings->mode),
            fn ($dto) => $dto->status === PaymentAttemptStatus::Captured,
        ));

        $issues = [];
        $matched = 0;
        $seenPaymentIds = [];

        foreach ($atGateway as $dto) {
            $seenPaymentIds[] = $dto->gatewayPaymentId;

            /** @var Payment|null $local */
            $local = Payment::where('gateway', $code)
                ->where(fn ($q) => $q->where('gateway_payment_id', $dto->gatewayPaymentId)->orWhere('gateway_order_id', (string) $dto->gatewayOrderId))
                ->first();

            if (! $local) {
                $issues[] = $this->issue('unknown_at_gateway', $dto->gatewayPaymentId, $dto->gatewayOrderId, $dto->amountPaise,
                    'Captured at the gateway but no Khilauna order has this payment (another site on the same account, or a lost record).');

                continue;
            }

            if ($local->status === PaymentAttemptStatus::Captured && $local->gateway_payment_id === $dto->gatewayPaymentId) {
                $matched++;
                // Fill in the gateway's fee when it was not known at capture
                $this->payments->recordFees($local, $dto);

                continue;
            }

            // Captured at the gateway but not recorded here (webhook missed): apply it now
            try {
                $this->payments->process($local, $dto);
                $issues[] = $this->issue('synced', $dto->gatewayPaymentId, $dto->gatewayOrderId, $dto->amountPaise,
                    "Was not recorded here; applied to order payment {$local->id}.");
            } catch (Throwable $e) {
                $issues[] = $this->issue('sync_failed', $dto->gatewayPaymentId, $dto->gatewayOrderId, $dto->amountPaise, mb_substr($e->getMessage(), 0, 300));
            }
        }

        $missing = Payment::where('gateway', $code)
            ->where('mode', $settings->mode->value)
            ->where('status', PaymentAttemptStatus::Captured->value)
            ->whereBetween('captured_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->whereNotIn('gateway_payment_id', $seenPaymentIds === [] ? [''] : $seenPaymentIds)
            ->get();

        foreach ($missing as $local) {
            $issues[] = $this->issue('not_at_gateway', $local->gateway_payment_id, $local->gateway_order_id, $local->amount_paise,
                'Recorded as paid here but the gateway did not list it as captured.');

            if ($local->flag === null) {
                $local->update(['flag' => self::FLAG_NOT_AT_GATEWAY, 'flag_note' => 'Daily check '.$from->toDateString().': not listed as captured by the gateway.']);
            }
        }

        if ($issues !== []) {
            Log::warning('Payment reconciliation found issues', ['date' => $from->toDateString(), 'count' => count($issues)]);
        }

        // whereDate: SQLite keeps a time on date columns, MariaDB does not
        $record = PaymentReconciliation::where('gateway', $code)
            ->where('mode', $settings->mode->value)
            ->whereDate('for_date', $from->toDateString())
            ->first() ?? new PaymentReconciliation(['gateway' => $code, 'mode' => $settings->mode->value, 'for_date' => $from->toDateString()]);
        $record->fill(['gateway_captured' => count($atGateway), 'matched' => $matched, 'issues' => $issues])->save();

        return $record;
    }

    /**
     * @return array{type: string, gateway_payment_id: string|null, gateway_order_id: string|null, amount_paise: int, note: string}
     */
    private function issue(string $type, ?string $paymentId, ?string $orderId, int $amountPaise, string $note): array
    {
        return ['type' => $type, 'gateway_payment_id' => $paymentId, 'gateway_order_id' => $orderId, 'amount_paise' => $amountPaise, 'note' => $note];
    }
}
