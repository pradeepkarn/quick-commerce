<?php

namespace App\Payments\Services;

use App\Models\CustomerOrder;
use App\Models\CustomerOrderTransaction;
use App\Models\User;
use App\Payments\Contracts\OnlinePaymentGatewayInterface;
use App\Payments\DTOs\GatewayPaymentDto;
use App\Payments\DTOs\GatewayRefundDto;
use App\Payments\Enums\PaymentAttemptStatus;
use App\Payments\Enums\PaymentMode;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Online payments for app orders (customer_orders), through the gateway chosen in Admin → Payments (Razorpay).
 *
 * - start(): our server creates the gateway order for the order's total, so the amount can't be changed in the app
 * - verify(): the app's checkout result is trusted only when the gateway's signature checks out
 * - applyGatewayPayment() / applyGatewayRefund(): webhooks, for when the app closes before it can report back
 * - refund(): a real refund through the gateway when a paid order is cancelled
 *
 * A charge transaction remembers the gateway, its mode (test or live) and the gateway order, so a later step uses the
 * same keys even if an admin switches the mode in between.
 */
class AppOrderPaymentService
{
    public const TYPE_CHARGE = 'charge';

    public const TYPE_REFUND = 'refund';

    /** A refund the team pays by hand (cash on delivery orders), then marks paid */
    public const GATEWAY_MANUAL = 'manual';

    public function __construct(
        private readonly PaymentSettingsService $settings,
        private readonly PaymentGatewayManager $gateways,
    ) {}

    /** Whether customers may choose an online method right now. */
    public function onlineAvailable(): bool
    {
        $settings = $this->settings->get();
        if (! $settings->onlineEnabled || $settings->onlineGateway === null || ! $this->gateways->has($settings->onlineGateway)) {
            return false;
        }
        $gateway = $this->gateways->get($settings->onlineGateway);

        return $gateway instanceof OnlinePaymentGatewayInterface && $gateway->isConfigured($settings->mode);
    }

    /**
     * Create the gateway order for a new app order, before the order is saved (place order). The caller stores the
     * result with chargeAttributes() and checks the amount again inside its transaction.
     *
     * @return array{gateway: string, gatewayOrderId: string, mode: PaymentMode}
     *
     * @throws DomainException when online payment is off, or the gateway can't be reached
     */
    public function openCharge(string $orderId, string $orderNumber, int $amountPaise): array
    {
        if (! $this->onlineAvailable()) {
            throw new DomainException('Online payment is not available right now. Please choose cash on delivery or try again later.');
        }

        $settings = $this->settings->get();
        $gatewayCode = (string) $settings->onlineGateway;

        try {
            $gatewayOrder = $this->online($gatewayCode)->createOrder(
                $orderNumber,
                ['customer_order_id' => $orderId, 'order_number' => $orderNumber],
                $amountPaise,
                $settings->mode,
            );
        } catch (Throwable $e) {
            Log::warning("App payment start failed for order {$orderNumber}: {$e->getMessage()}");

            throw new DomainException('We could not reach the payment gateway. Please try again in a minute.');
        }

        return ['gateway' => $gatewayCode, 'gatewayOrderId' => $gatewayOrder->gatewayOrderId, 'mode' => $settings->mode];
    }

    /**
     * The charge transaction's columns for a charge opened with openCharge().
     *
     * @param  array{gateway: string, gatewayOrderId: string, mode: PaymentMode}  $charge
     * @return array<string, mixed>
     */
    public function chargeAttributes(array $charge, int $amountPaise, string $paymentMethod): array
    {
        return [
            'type' => self::TYPE_CHARGE,
            'gateway' => $charge['gateway'],
            'status' => 'pending',
            'amount' => $amountPaise,
            'gateway_order_id' => $charge['gatewayOrderId'],
            'meta' => ['payment_method' => $paymentMethod, 'mode' => $charge['mode']->value],
        ];
    }

    /**
     * Create (or reuse) the gateway order for this order and return what the app's checkout opens with.
     *
     * @return array{keyId: string, razorpayOrderId: string, amount: int, currency: string, prefill: array{name: string|null, contact: string, email: string|null}}
     *
     * @throws DomainException when online payment is off, or the gateway can't be reached
     */
    public function start(CustomerOrder $order, User $user): array
    {
        if ($order->payment_method === 'cod' || $order->payment_status === 'paid') {
            throw new DomainException('This order does not have a pending online payment.');
        }
        if (! $this->onlineAvailable()) {
            throw new DomainException('Online payment is not available right now. Please choose cash on delivery or try again later.');
        }

        $settings = $this->settings->get();
        $gatewayCode = (string) $settings->onlineGateway;
        $gateway = $this->online($gatewayCode);
        $amount = (int) $order->grand_total;

        $charge = $this->charge($order);
        $reusable = $charge !== null
            && $charge->status === 'pending'
            && filled($charge->gateway_order_id)
            && (int) $charge->amount === $amount
            && $charge->gateway === $gatewayCode
            && $this->modeOf($charge) === $settings->mode;

        if (! $reusable) {
            try {
                $gatewayOrder = $gateway->createOrder(
                    $order->order_number,
                    ['customer_order_id' => (string) $order->id, 'order_number' => $order->order_number],
                    $amount,
                    $settings->mode,
                );
            } catch (Throwable $e) {
                Log::warning("App payment start failed for order {$order->order_number}: {$e->getMessage()}");

                throw new DomainException('We could not reach the payment gateway. Please try again in a minute.');
            }

            DB::transaction(function () use ($order, $gatewayCode, $gatewayOrder, $amount, $settings) {
                $order->forceFill(['razorpay_order_id' => $gatewayOrder->gatewayOrderId])->save();
                CustomerOrderTransaction::query()->updateOrCreate(
                    ['customer_order_id' => $order->id, 'type' => self::TYPE_CHARGE],
                    [
                        'gateway' => $gatewayCode,
                        'status' => 'pending',
                        'amount' => $amount,
                        'gateway_order_id' => $gatewayOrder->gatewayOrderId,
                        'gateway_payment_id' => null,
                        'meta' => ['payment_method' => $order->payment_method, 'mode' => $settings->mode->value],
                    ],
                );
            });
        }

        $address = (array) $order->address_snapshot;

        return [
            'keyId' => (string) $gateway->publicKey($settings->mode),
            'razorpayOrderId' => (string) $order->fresh()?->razorpay_order_id,
            'amount' => $amount,
            'currency' => 'INR',
            'prefill' => [
                'name' => $user->name ?: (isset($address['name']) ? (string) $address['name'] : null),
                'contact' => (string) ($user->phone ?? ($address['phone'] ?? '')),
                'email' => $user->email ?: null,
            ],
        ];
    }

    /**
     * The app's checkout result. Marks the order paid only when the gateway's signature over its own order id and the
     * payment id is valid. Returns false (and changes nothing) otherwise.
     */
    public function verify(CustomerOrder $order, string $gatewayOrderId, string $gatewayPaymentId, string $signature): bool
    {
        $charge = $this->charge($order);
        if ($charge === null || ! filled($charge->gateway_order_id) || $gatewayOrderId !== $charge->gateway_order_id) {
            return false;
        }

        $verifiedPaymentId = $this->online($charge->gateway)->verifyReturn((string) $charge->gateway_order_id, [
            'razorpay_order_id' => $gatewayOrderId,
            'razorpay_payment_id' => $gatewayPaymentId,
            'razorpay_signature' => $signature,
        ], $this->modeOf($charge));

        if ($verifiedPaymentId === null) {
            return false;
        }

        $this->markPaid($order, $verifiedPaymentId);

        return true;
    }

    /**
     * A payment event from the gateway's webhook. Returns false when no app order has this gateway order.
     */
    public function applyGatewayPayment(string $gatewayCode, GatewayPaymentDto $payment): bool
    {
        $charge = CustomerOrderTransaction::query()
            ->where('type', self::TYPE_CHARGE)
            ->where('gateway', $gatewayCode)
            ->where(function ($query) use ($payment) {
                $query->where('gateway_order_id', (string) $payment->gatewayOrderId)
                    ->orWhere('gateway_payment_id', $payment->gatewayPaymentId);
            })
            ->first();
        if ($charge === null) {
            return false;
        }

        /** @var CustomerOrder $order */
        $order = CustomerOrder::query()->findOrFail($charge->customer_order_id);

        if ($payment->status === PaymentAttemptStatus::Captured && $payment->amountPaise >= (int) $charge->amount) {
            $this->markPaid($order, $payment->gatewayPaymentId);
        } elseif ($payment->status === PaymentAttemptStatus::Failed && $charge->status === 'pending') {
            // The order stays open: the customer can try again from the app
            $charge->forceFill(['meta' => [...(array) $charge->meta, 'last_failure' => $payment->failureReason]])->save();
        }

        return true;
    }

    /**
     * Refund a paid online order in full through the gateway (cancelled orders). Safe to call twice.
     *
     * @throws DomainException when the gateway refuses the refund
     */
    public function refund(CustomerOrder $order, string $reason): ?CustomerOrderTransaction
    {
        $charge = $this->charge($order);
        if ($charge === null || $charge->status !== 'captured' || ! filled($charge->gateway_payment_id)) {
            return null;
        }

        $existing = CustomerOrderTransaction::query()->where('customer_order_id', $order->id)->where('type', self::TYPE_REFUND)->first();
        if ($existing !== null) {
            return $existing;
        }

        try {
            $refund = $this->online($charge->gateway)->refund(
                (string) $charge->gateway_payment_id,
                (int) $charge->amount,
                'refund-'.$order->order_number,
                $this->modeOf($charge),
            );
        } catch (Throwable $e) {
            Log::warning("App refund failed for order {$order->order_number}: {$e->getMessage()}");

            throw new DomainException('We could not start the refund. Our team will refund you shortly.');
        }

        return DB::transaction(function () use ($order, $charge, $refund, $reason) {
            $transaction = CustomerOrderTransaction::query()->create([
                'customer_order_id' => $order->id,
                'type' => self::TYPE_REFUND,
                'gateway' => $charge->gateway,
                'status' => $this->refundStatus($refund),
                'amount' => $refund->amountPaise,
                'gateway_order_id' => $charge->gateway_order_id,
                'gateway_payment_id' => $charge->gateway_payment_id,
                'gateway_refund_id' => $refund->gatewayRefundId,
                'meta' => ['reason' => $reason, 'error' => $refund->error],
            ]);
            $this->syncRefundedStatus($order, $transaction);

            return $transaction;
        });
    }

    /**
     * A refund event from the gateway's webhook. Returns false when no app refund has this id.
     */
    public function applyGatewayRefund(string $gatewayCode, GatewayRefundDto $refund): bool
    {
        $transaction = CustomerOrderTransaction::query()
            ->where('type', self::TYPE_REFUND)
            ->where('gateway', $gatewayCode)
            ->where('gateway_refund_id', $refund->gatewayRefundId)
            ->first();
        if ($transaction === null) {
            return false;
        }

        DB::transaction(function () use ($transaction, $refund) {
            $transaction->forceFill([
                'status' => $this->refundStatus($refund),
                'meta' => [...(array) $transaction->meta, 'error' => $refund->error],
            ])->save();
            /** @var CustomerOrder $order */
            $order = CustomerOrder::query()->findOrFail($transaction->customer_order_id);
            $this->syncRefundedStatus($order, $transaction);
        });

        return true;
    }

    /**
     * Paid: the order moves from placed to accepted, once, however many times this runs. Money that arrives for an
     * order already cancelled (for example, unpaid too long) goes straight back.
     */
    private function markPaid(CustomerOrder $order, string $gatewayPaymentId): void
    {
        $paidAfterCancel = DB::transaction(function () use ($order, $gatewayPaymentId): bool {
            /** @var CustomerOrder $locked */
            $locked = CustomerOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            CustomerOrderTransaction::query()
                ->where('customer_order_id', $locked->id)
                ->where('type', self::TYPE_CHARGE)
                ->where('status', '!=', 'captured')
                ->update(['status' => 'captured', 'gateway_payment_id' => $gatewayPaymentId]);

            if ($locked->status === 'cancelled') {
                return true;
            }
            if ($locked->payment_status === 'paid') {
                return false;
            }

            $locked->payment_status = 'paid';
            if ($locked->status === 'placed') {
                $locked->status = 'accepted';
                $timeline = (array) $locked->timeline;
                $timeline[] = ['status' => 'accepted', 'label' => 'Order confirmed', 'at' => now()->toIso8601String()];
                $locked->timeline = $timeline;
            }
            $locked->save();

            return false;
        });

        if ($paidAfterCancel) {
            try {
                $this->refund($order, 'paid_after_cancellation');
            } catch (DomainException $e) {
                report($e);
            }
        }
    }

    /**
     * What the customer can still get back: what they paid (online charge, or cash on delivery) less refunds that
     * have not failed.
     */
    public function refundableAmount(CustomerOrder $order): int
    {
        $charge = $this->charge($order);
        if ($charge !== null && $charge->status === 'captured') {
            $paid = (int) $charge->amount;
        } elseif ($order->payment_method === 'cod' && in_array($order->payment_status, ['paid', 'partially_refunded'], true)) {
            $paid = (int) $order->grand_total;
        } else {
            return 0;
        }

        return max(0, $paid - $this->refundedSoFar($order));
    }

    /**
     * Pay part of a delivered order back (items missing or damaged). Online: through the gateway, at once. Cash on
     * delivery: a manual refund the team pays (UPI or bank) and then marks paid. The caller makes sure it runs once.
     *
     * @throws DomainException when it is more than can be refunded, or the gateway refuses it
     */
    public function refundPart(CustomerOrder $order, int $amountPaise, string $receipt, string $reason): CustomerOrderTransaction
    {
        if ($amountPaise <= 0 || $amountPaise > $this->refundableAmount($order)) {
            throw new DomainException('That is more than the customer can still get back.');
        }

        $charge = $this->charge($order);
        if ($charge === null || $charge->status !== 'captured' || ! filled($charge->gateway_payment_id)) {
            $transaction = CustomerOrderTransaction::query()->create([
                'customer_order_id' => $order->id,
                'type' => self::TYPE_REFUND,
                'gateway' => self::GATEWAY_MANUAL,
                'status' => 'pending',
                'amount' => $amountPaise,
                'meta' => ['reason' => $reason, 'receipt' => $receipt],
            ]);
            $this->syncRefundedStatus($order, $transaction);

            return $transaction;
        }

        try {
            $refund = $this->online($charge->gateway)->refund((string) $charge->gateway_payment_id, $amountPaise, $receipt, $this->modeOf($charge));
        } catch (Throwable $e) {
            Log::warning("App part refund failed for order {$order->order_number}: {$e->getMessage()}");

            throw new DomainException('The payment gateway did not accept the refund. Nothing was refunded; try again.');
        }

        $transaction = CustomerOrderTransaction::query()->create([
            'customer_order_id' => $order->id,
            'type' => self::TYPE_REFUND,
            'gateway' => $charge->gateway,
            'status' => $this->refundStatus($refund),
            'amount' => $refund->amountPaise,
            'gateway_order_id' => $charge->gateway_order_id,
            'gateway_payment_id' => $charge->gateway_payment_id,
            'gateway_refund_id' => $refund->gatewayRefundId,
            'meta' => ['reason' => $reason, 'receipt' => $receipt, 'error' => $refund->error],
        ]);
        $this->syncRefundedStatus($order, $transaction);

        return $transaction;
    }

    /**
     * The team paid a manual (cash on delivery) refund: record how, e.g. the UPI reference.
     */
    public function markManualRefundPaid(CustomerOrderTransaction $refund, string $reference): void
    {
        if ($refund->type !== self::TYPE_REFUND || $refund->gateway !== self::GATEWAY_MANUAL || $refund->status === 'processed') {
            return;
        }

        $refund->forceFill(['status' => 'processed', 'meta' => [...(array) $refund->meta, 'reference' => $reference, 'paid_at' => now()->toIso8601String()]])->save();
        /** @var CustomerOrder $order */
        $order = CustomerOrder::query()->findOrFail($refund->customer_order_id);
        $this->syncRefundedStatus($order, $refund);
    }

    private function refundedSoFar(CustomerOrder $order): int
    {
        return (int) CustomerOrderTransaction::query()
            ->where('customer_order_id', $order->id)
            ->where('type', self::TYPE_REFUND)
            ->where('status', '!=', 'failed')
            ->sum('amount');
    }

    /**
     * Refunded in full once refunds paid out cover what the customer paid; partly refunded before that.
     */
    private function syncRefundedStatus(CustomerOrder $order, CustomerOrderTransaction $refund): void
    {
        $order->refresh();
        $charge = $this->charge($order);
        $paid = $charge !== null && $charge->status === 'captured' ? (int) $charge->amount : (int) $order->grand_total;
        $processed = (int) CustomerOrderTransaction::query()
            ->where('customer_order_id', $order->id)
            ->where('type', self::TYPE_REFUND)
            ->where('status', 'processed')
            ->sum('amount');

        if ($processed >= $paid && $processed > 0) {
            $order->forceFill(['payment_status' => 'refunded'])->save();
        } elseif ($processed > 0 && in_array($order->payment_status, ['paid', 'partially_refunded'], true)) {
            $order->forceFill(['payment_status' => 'partially_refunded'])->save();
        }
    }

    private function refundStatus(GatewayRefundDto $refund): string
    {
        return match ($refund->status) {
            GatewayRefundDto::STATUS_PROCESSED => 'processed',
            GatewayRefundDto::STATUS_FAILED => 'failed',
            default => 'pending',
        };
    }

    private function charge(CustomerOrder $order): ?CustomerOrderTransaction
    {
        return CustomerOrderTransaction::query()
            ->where('customer_order_id', $order->id)
            ->where('type', self::TYPE_CHARGE)
            ->first();
    }

    private function modeOf(CustomerOrderTransaction $charge): PaymentMode
    {
        $mode = ((array) $charge->meta)['mode'] ?? null;

        return is_string($mode) ? (PaymentMode::tryFrom($mode) ?? $this->settings->get()->mode) : $this->settings->get()->mode;
    }

    private function online(string $gatewayCode): OnlinePaymentGatewayInterface
    {
        $gateway = $this->gateways->get($gatewayCode);
        if (! $gateway instanceof OnlinePaymentGatewayInterface) {
            throw new DomainException('Online payment is not available right now.');
        }

        return $gateway;
    }
}
