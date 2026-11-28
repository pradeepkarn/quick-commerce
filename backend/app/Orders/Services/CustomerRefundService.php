<?php

namespace App\Orders\Services;

use App\Coupons\Contracts\CouponRedemptionInterface;
use App\Mail\RefundStatusMail;
use App\Models\Admin;
use App\Models\User;
use App\Orders\Contracts\CustomerRefundServiceInterface;
use App\Orders\DTOs\CustomerRefundDto;
use App\Orders\Enums\PaymentMethod;
use App\Orders\Enums\RefundStatus;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Events\CustomerRefundChanged;
use App\Orders\Events\DeliveryFeeRefunded;
use App\Orders\Models\CustomerRefund;
use App\Orders\Models\CustomerRefundItem;
use App\Orders\Models\OrderItem;
use App\Orders\Models\SellerOrder;
use App\Payments\Contracts\GatewayRefundInterface;
use App\Payments\DTOs\GatewayRefundDto;
use App\Support\AdminPermissions;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

class CustomerRefundService implements CustomerRefundServiceInterface
{
    public const GATEWAY_FAILED_REASON = 'The refund to your original payment method did not go through. Add your UPI ID or bank details and we will pay you directly.';

    public function __construct(
        protected CouponRedemptionInterface $couponRedemption,
    ) {}

    public function createRefund(string $sourceType, string $sourceId, string $sellerOrderId, array $units, bool $customerPaid, ?int $amountPaise = null, bool $withDelivery = false): CustomerRefundDto
    {
        if ($sourceType === '' || $sourceId === '' || $units === []) {
            throw new DomainException('A refund needs a source and at least one item.');
        }

        return DB::transaction(function () use ($sourceType, $sourceId, $sellerOrderId, $units, $customerPaid, $amountPaise, $withDelivery) {
            if (CustomerRefund::where('source_type', $sourceType)->where('source_id', $sourceId)->exists()) {
                throw new DomainException("A refund already exists for {$sourceType} {$sourceId}.");
            }

            /** @var SellerOrder $sellerOrder */
            $sellerOrder = SellerOrder::with('order')->findOrFail($sellerOrderId);

            // Lock the lines so concurrent refunds cannot both pass the quantity guard
            $items = OrderItem::where('seller_order_id', $sellerOrderId)
                ->whereIn('id', array_keys($units))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lines = [];
            foreach ($units as $orderItemId => $unitCount) {
                /** @var OrderItem|null $item */
                $item = $items->get($orderItemId);
                if (! $item) {
                    throw new DomainException("Order item {$orderItemId} does not belong to this order.");
                }

                $unitCount = (int) $unitCount;
                $prior = $this->refundedUnits((int) $item->id);
                if ($unitCount <= 0 || $prior + $unitCount > (int) $item->qty) {
                    throw new DomainException("Cannot refund {$unitCount} unit(s) of {$item->title}: {$prior} of {$item->qty} already refunded.");
                }

                $lines[] = [
                    'item' => $item,
                    'units' => $unitCount,
                    'prior' => $prior,
                    'amount' => UnitRefundCalculator::calculate(
                        unitPricePaise: (int) $item->unit_price,
                        lineQty: (int) $item->qty,
                        lineCouponPaise: (int) $item->coupon_discount_amount,
                        unitsPrior: $prior,
                        units: $unitCount,
                    ),
                ];
            }

            $total = array_sum(array_map(fn ($line) => $line['amount']->amountPaise, $lines));
            $unitsValue = $total;

            // An admin may refund less than the units are worth (e.g. QC failed); never more
            if ($amountPaise !== null) {
                if ($amountPaise < 1 || $amountPaise > $total) {
                    throw new DomainException('The refund must be between ₹0.01 and ₹'.number_format($total / 100, 2).'.');
                }
                $total = $amountPaise;
            }

            // The delivery charge goes back once, with the package's last units, when the customer is not at fault
            $deliveryPaise = $withDelivery ? $this->deliveryOwed($sellerOrder, $lines) : 0;
            $total += $deliveryPaise;

            /** @var CustomerRefund $refund */
            $refund = CustomerRefund::create([
                'order_id' => $sellerOrder->order_id,
                'seller_order_id' => $sellerOrder->id,
                'user_id' => (int) $sellerOrder->order->user_id,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                // Cash owed back: nothing when the customer was never charged (the per-unit value stays on the items)
                'amount_paise' => $customerPaid ? $total : 0,
                'delivery_fee_paise' => $customerPaid ? $deliveryPaise : 0,
                'status' => $customerPaid && $total > 0 ? RefundStatus::Pending : RefundStatus::NotCollected,
            ]);
            if ($refund->delivery_fee_paise > 0) {
                event(new DeliveryFeeRefunded((string) $sellerOrder->id, (string) $refund->id, $refund->delivery_fee_paise, $sourceType === OrderService::CANCELLATION_REFUND_SOURCE));
            }

            // Online orders: back to the card or UPI they paid with, once everything around this refund is committed
            if ($refund->status === RefundStatus::Pending && $sellerOrder->order->payment_method === PaymentMethod::Online) {
                $refundId = $refund->id;
                DB::afterCommit(fn () => $this->sendToOriginalMethodSafely($refundId));
            } elseif ($refund->status === RefundStatus::Pending) {
                // Cash on delivery: the owner pays it by hand (docs/prompts/order-alerts.md, R3)
                $refundId = $refund->id;
                DB::afterCommit(fn () => event(new CustomerRefundChanged($refundId, CustomerRefundChanged::STARTED)));
            }

            foreach ($lines as $line) {
                CustomerRefundItem::create([
                    'customer_refund_id' => $refund->id,
                    'order_item_id' => $line['item']->id,
                    'units' => $line['units'],
                    'gross_paise' => $line['amount']->grossPaise,
                    'coupon_share_paise' => $line['amount']->couponSharePaise,
                    'amount_paise' => $line['amount']->amountPaise,
                ]);

                $this->releaseCouponUnits($sellerOrder->order->order_number, $line['item'], $line['units'], $line['prior']);
            }

            // The seller's GST on these units is reversed by a credit note (scaled down if less was refunded)
            $refund->load('items');
            app(CreditNoteService::class)->forRefund($refund, $amountPaise !== null && $unitsValue > 0 ? $amountPaise / $unitsValue : null);

            return $this->toDto($refund);
        });
    }

    /**
     * The package's delivery charge, when the units being refunded now are the last ones not yet refunded and no
     * earlier refund gave it back.
     *
     * @param  list<array{item: OrderItem, units: int, prior: int, amount: mixed}>  $lines
     */
    protected function deliveryOwed(SellerOrder $sellerOrder, array $lines): int
    {
        $fee = (int) $sellerOrder->delivery_fee;
        if ($fee <= 0 || CustomerRefund::where('seller_order_id', $sellerOrder->id)->where('delivery_fee_paise', '>', 0)->exists()) {
            return 0;
        }

        $now = [];
        foreach ($lines as $line) {
            $now[(int) $line['item']->id] = $line['prior'] + $line['units'];
        }
        foreach (OrderItem::where('seller_order_id', $sellerOrder->id)->get() as $item) {
            $refunded = $now[(int) $item->id] ?? $this->refundedUnits((int) $item->id);
            if ($refunded < (int) $item->qty) {
                return 0;
            }
        }

        return $fee;
    }

    public function refundedUnits(int $orderItemId): int
    {
        return (int) CustomerRefundItem::where('order_item_id', $orderItemId)->sum('units');
    }

    public function hasOpenRefunds(int $userId): bool
    {
        return CustomerRefund::where('user_id', $userId)
            ->whereIn('status', [RefundStatus::Pending->value, RefundStatus::Processing->value, RefundStatus::Failed->value])
            ->exists();
    }

    public function customerChargedForUndeliveredUnits(string $sellerOrderId): bool
    {
        /** @var SellerOrder $sellerOrder */
        $sellerOrder = SellerOrder::with('order')->findOrFail($sellerOrderId);

        // Exhaustive on purpose: a prepaid method must decide this explicitly
        return match ($sellerOrder->order->payment_method) {
            PaymentMethod::CashOnDelivery => false,
            // Paid in full at checkout, so undelivered units were charged
            PaymentMethod::Online => true,
        };
    }

    public function amountOwedForUnits(string $sellerOrderId, array $units): int
    {
        return $this->customerChargedForUndeliveredUnits($sellerOrderId) ? 0 : $this->unitsValue($sellerOrderId, $units);
    }

    public function unitsValue(string $sellerOrderId, array $units): int
    {
        $items = OrderItem::where('seller_order_id', $sellerOrderId)->whereIn('id', array_keys($units))->get()->keyBy('id');

        $value = 0;
        foreach ($units as $orderItemId => $unitCount) {
            /** @var OrderItem|null $item */
            $item = $items->get($orderItemId);
            if (! $item) {
                throw new DomainException("Order item {$orderItemId} does not belong to this order.");
            }

            $value += UnitRefundCalculator::calculate(
                unitPricePaise: (int) $item->unit_price,
                lineQty: (int) $item->qty,
                lineCouponPaise: (int) $item->coupon_discount_amount,
                unitsPrior: $this->refundedUnits((int) $item->id),
                units: (int) $unitCount,
            )->amountPaise;
        }

        return $value;
    }

    public function updatePayoutDetails(string $refundId, int $userId, array $details): CustomerRefundDto
    {
        $validated = $this->validatePayoutDetails($details);

        return DB::transaction(function () use ($refundId, $userId, $validated) {
            /** @var CustomerRefund $refund */
            $refund = CustomerRefund::lockForUpdate()->findOrFail($refundId);

            if ($refund->user_id !== $userId) {
                throw new DomainException('This refund does not belong to you.');
            }

            if (! $refund->status->isOpen()) {
                throw new DomainException('Payout details can only be changed while the refund is pending or failed.');
            }

            $isUpi = $validated['payout_method'] === CustomerRefund::METHOD_UPI;
            $hadDetails = $refund->hasPayoutDetails();

            $refund->update([
                'payout_method' => $validated['payout_method'],
                'upi_id' => $isUpi ? $validated['upi_id'] : null,
                'bank_account_holder' => $isUpi ? null : $validated['bank_account_holder'],
                'bank_account_number' => $isUpi ? null : $validated['bank_account_number'],
                'bank_ifsc' => $isUpi ? null : $validated['bank_ifsc'],
                // New details on a failed refund put it back in the payout queue
                'status' => RefundStatus::Pending,
                'failure_reason' => null,
                'failed_at' => null,
            ]);

            // The owner hears that a refund can now be paid by hand (docs/prompts/order-alerts.md, R3)
            $change = $hadDetails ? CustomerRefundChanged::DETAILS_CHANGED : CustomerRefundChanged::DETAILS_ADDED;
            DB::afterCommit(fn () => event(new CustomerRefundChanged($refund->id, $change)));

            return $this->toDto($refund);
        });
    }

    public function markPaid(string $refundId, string $utr, int $adminId): CustomerRefundDto
    {
        $utr = strtoupper(trim($utr));
        if (! preg_match('/^[A-Z0-9]{6,64}$/', $utr)) {
            throw new DomainException('Enter the bank or UPI reference (UTR): 6 to 64 letters or digits.');
        }

        $refund = DB::transaction(function () use ($refundId, $utr, $adminId) {
            /** @var CustomerRefund $refund */
            $refund = CustomerRefund::lockForUpdate()->findOrFail($refundId);

            if ($refund->status !== RefundStatus::Pending) {
                throw new DomainException("Only a pending refund can be marked paid (this one is {$refund->status->label()}).");
            }

            if (! $refund->hasPayoutDetails()) {
                throw new DomainException('The customer has not provided UPI or bank details yet.');
            }

            $refund->update([
                'status' => RefundStatus::Paid,
                'utr' => $utr,
                'paid_at' => now(),
                'processed_by_admin_id' => $adminId,
            ]);

            return $refund;
        });

        $this->notify($refund);

        return $this->toDto($refund);
    }

    public function markFailed(string $refundId, string $reason, int $adminId): CustomerRefundDto
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException('Give a reason for the failed refund.');
        }

        $refund = DB::transaction(function () use ($refundId, $reason, $adminId) {
            /** @var CustomerRefund $refund */
            $refund = CustomerRefund::lockForUpdate()->findOrFail($refundId);

            if ($refund->status !== RefundStatus::Pending) {
                throw new DomainException("Only a pending refund can be marked failed (this one is {$refund->status->label()}).");
            }

            $refund->update([
                'status' => RefundStatus::Failed,
                'failure_reason' => $reason,
                'failed_at' => now(),
                'processed_by_admin_id' => $adminId,
            ]);

            return $refund;
        });

        $this->notify($refund);

        return $this->toDto($refund);
    }

    public function applyGatewayRefund(string $gateway, GatewayRefundDto $update): bool
    {
        if ($update->gatewayRefundId === '') {
            return false;
        }

        // A refund made in the gateway's dashboard: the shop has no record of its ID yet (docs/prompts/order-alerts.md)
        if (! CustomerRefund::where('gateway', $gateway)->where('gateway_refund_id', $update->gatewayRefundId)->exists()) {
            return $this->matchDashboardRefund($gateway, $update);
        }

        $changed = DB::transaction(function () use ($gateway, $update) {
            /** @var CustomerRefund|null $refund */
            $refund = CustomerRefund::where('gateway', $gateway)
                ->where('gateway_refund_id', $update->gatewayRefundId)
                ->lockForUpdate()
                ->first();

            if (! $refund) {
                return null;
            }

            if ($refund->status !== RefundStatus::Processing) {
                return false;
            }

            if ($update->isProcessed()) {
                $refund->update(['status' => RefundStatus::Paid, 'gateway_status' => $update->status, 'paid_at' => now()]);

                return $refund;
            }

            if ($update->isFailed()) {
                $refund->update([
                    'status' => RefundStatus::Failed,
                    'gateway_status' => $update->status,
                    'failure_reason' => self::GATEWAY_FAILED_REASON,
                    'failed_at' => now(),
                ]);

                return $refund;
            }

            return false;
        });

        if ($changed instanceof CustomerRefund) {
            $this->notify($changed);
        }

        return $changed !== null;
    }

    public function recordGatewayRefund(string $refundId, string $gatewayRefundId, int $adminId): CustomerRefundDto
    {
        $gatewayRefundId = trim($gatewayRefundId);
        if (! preg_match('/^rfnd_[A-Za-z0-9]{6,40}$/', $gatewayRefundId)) {
            throw new DomainException('Enter the Razorpay refund ID, like rfnd_AbC123xYz (Razorpay dashboard: Transactions, Refunds).');
        }

        /** @var CustomerRefund $refund */
        $refund = CustomerRefund::with('order')->findOrFail($refundId);
        $this->assertRecordable($refund);
        if (CustomerRefund::where('gateway_refund_id', $gatewayRefundId)->exists()) {
            throw new DomainException('That refund ID is already recorded on another refund.');
        }

        $update = app(GatewayRefundInterface::class)->findOrderRefund($refund->order_id, $gatewayRefundId);
        if ($update->isFailed()) {
            throw new DomainException('Razorpay says that refund failed, so the customer has not been paid. Refund again in Razorpay, or pay by UPI or bank here.');
        }
        if ($update->amountPaise !== $refund->amount_paise) {
            throw new DomainException(sprintf(
                'That Razorpay refund is ₹%s, but this refund is ₹%s. Record it only when the amounts match.',
                number_format($update->amountPaise / 100, 2), number_format($refund->amount_paise / 100, 2),
            ));
        }

        return $this->toDto($this->recordFromGateway($refund->id, $update, $adminId));
    }

    public function syncGatewayRefunds(): int
    {
        $count = 0;

        CustomerRefund::where('status', RefundStatus::Processing->value)
            ->whereNotNull('gateway_refund_id')
            ->where('updated_at', '<=', now()->subMinutes(15))
            ->orderBy('updated_at')
            ->each(function (CustomerRefund $refund) use (&$count) {
                $update = app(GatewayRefundInterface::class)->refundStatus($refund->order_id, (string) $refund->gateway_refund_id);
                if ($update === null || (! $update->isProcessed() && ! $update->isFailed())) {
                    $refund->touch(); // look again later, oldest first

                    return;
                }

                if ($this->applyGatewayRefund((string) $refund->gateway, $update)) {
                    $count++;
                }
            });

        return $count;
    }

    /**
     * A gateway refund the shop didn't start (made in the dashboard), from a webhook: recorded on the order's oldest
     * pending refund of exactly that amount. Nothing happens when none matches; admin can still record it by hand.
     */
    protected function matchDashboardRefund(string $gateway, GatewayRefundDto $update): bool
    {
        if ($update->isFailed() || $update->gatewayPaymentId === null) {
            return false;
        }

        $orderId = app(GatewayRefundInterface::class)->orderIdForPayment($gateway, $update->gatewayPaymentId);
        if ($orderId === null) {
            return false;
        }

        /** @var CustomerRefund|null $refund */
        $refund = CustomerRefund::with('order')->where('order_id', $orderId)
            ->where('status', RefundStatus::Pending->value)
            ->whereNull('gateway_refund_id')
            ->where('amount_paise', $update->amountPaise)
            ->oldest()
            ->first();
        if ($refund === null || $refund->order->payment_method !== PaymentMethod::Online) {
            return false;
        }

        try {
            $this->recordFromGateway($refund->id, $update->withGateway($gateway), null);
        } catch (DomainException) {
            return false; // changed meanwhile (paid by hand, or recorded by admin)
        }

        return true;
    }

    /** Only a pending refund of an online order, without a gateway refund yet, can be recorded as refunded there. */
    protected function assertRecordable(CustomerRefund $refund): void
    {
        if ($refund->status !== RefundStatus::Pending) {
            throw new DomainException("Only a pending refund can be recorded (this one is {$refund->status->label()}).");
        }
        if ($refund->order->payment_method !== PaymentMethod::Online) {
            throw new DomainException('This order was not paid online, so there is no Razorpay refund to record.');
        }
        if ($refund->gateway_refund_id !== null) {
            throw new DomainException('This refund already has a Razorpay refund ID.');
        }
    }

    /**
     * Records a gateway refund on a pending refund: back to the original payment method, paid when the gateway says
     * processed (else processing, finished by the 15-minute check). UPI or bank details asked for earlier are no longer
     * needed and are removed. The customer hears when it is paid.
     */
    protected function recordFromGateway(string $refundId, GatewayRefundDto $update, ?int $adminId): CustomerRefund
    {
        $refund = DB::transaction(function () use ($refundId, $update, $adminId) {
            /** @var CustomerRefund $refund */
            $refund = CustomerRefund::with('order')->lockForUpdate()->findOrFail($refundId);
            $this->assertRecordable($refund);

            $refund->update([
                'gateway' => $update->gateway,
                'gateway_refund_id' => $update->gatewayRefundId,
                'gateway_status' => $update->status,
                'payout_method' => CustomerRefund::METHOD_ORIGINAL,
                'upi_id' => null,
                'bank_account_holder' => null,
                'bank_account_number' => null,
                'bank_ifsc' => null,
                'status' => $update->isProcessed() ? RefundStatus::Paid : RefundStatus::Processing,
                'paid_at' => $update->isProcessed() ? now() : null,
                'processed_by_admin_id' => $adminId,
            ]);

            return $refund;
        });

        if ($refund->status === RefundStatus::Paid) {
            $this->notify($refund);
        }

        return $refund;
    }

    /**
     * Send a pending refund of an online order back through the gateway. If the gateway cannot take it, the refund stays
     * pending for a manual payout: the customer is asked for UPI or bank details as for COD.
     */
    /**
     * Sending a refund to the gateway runs after the cancellation or return is saved: a failure here must never undo
     * that or show the customer an error page. It is logged, and the owner is told the refund needs a look.
     */
    protected function sendToOriginalMethodSafely(string $refundId): void
    {
        try {
            $this->sendToOriginalMethod($refundId);
        } catch (\Throwable $e) {
            Log::error("Refund {$refundId} could not be sent: {$e->getMessage()}");
            event(new CustomerRefundChanged($refundId, CustomerRefundChanged::NEEDS_ACTION));
        }
    }

    protected function sendToOriginalMethod(string $refundId): void
    {
        /** @var CustomerRefund|null $refund */
        $refund = CustomerRefund::with('order')->find($refundId);
        if (! $refund || $refund->status !== RefundStatus::Pending || $refund->gateway_refund_id !== null
            || $refund->order->payment_method !== PaymentMethod::Online || $refund->amount_paise <= 0) {
            return;
        }

        // Hold, then capture (docs/prompts/hold-capture.md): the money was only held, never charged
        $gateway = app(GatewayRefundInterface::class);
        if ($gateway->paymentIsHeld($refund->order_id)) {
            $open = SellerOrder::where('order_id', $refund->order_id)->where('status', '!=', SellerOrderStatus::Cancelled->value)->exists();
            if ($open) {
                // Other packages go ahead: the payment is captured when they are packed, and this refund is sent then
                CustomerRefund::whereKey($refund->id)->where('status', RefundStatus::Pending->value)->update(['gateway_status' => 'awaiting_capture', 'updated_at' => now()]);

                return;
            }
            // Nothing will ever be captured: the hold is released and the bank gives the money back
            $gateway->releaseHold($refund->order_id);
            $updated = CustomerRefund::whereKey($refund->id)->where('status', RefundStatus::Pending->value)->whereNull('gateway_refund_id')->update([
                'payout_method' => CustomerRefund::METHOD_HOLD_RELEASED,
                'gateway_status' => 'hold_released',
                'status' => RefundStatus::Paid->value,
                'paid_at' => now(),
                'updated_at' => now(),
            ]);
            if ($updated === 1) {
                $this->notify($refund->refresh());
            }

            return;
        }

        $result = $gateway->refundToOriginalMethod($refund->order_id, $refund->amount_paise, 'refund-'.$refund->id);
        if ($result === null || $result->isFailed() || $result->gateway === null) {
            Log::warning("Refund {$refund->id} could not go back to the original payment method; it waits for a manual payout.");
            event(new CustomerRefundChanged($refund->id, CustomerRefundChanged::NEEDS_ACTION));

            return;
        }

        // Only while still pending without an ID: the gateway's webhook may have recorded this refund meanwhile
        $updated = CustomerRefund::whereKey($refund->id)
            ->where('status', RefundStatus::Pending->value)
            ->whereNull('gateway_refund_id')
            ->update([
                'gateway' => $result->gateway,
                'gateway_refund_id' => $result->gatewayRefundId,
                'gateway_status' => $result->status,
                'payout_method' => CustomerRefund::METHOD_ORIGINAL,
                'status' => ($result->isProcessed() ? RefundStatus::Paid : RefundStatus::Processing)->value,
                'paid_at' => $result->isProcessed() ? now() : null,
                'updated_at' => now(),
            ]);

        if ($updated === 1 && $result->isProcessed()) {
            $this->notify($refund->refresh());
        }
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, string>
     */
    protected function validatePayoutDetails(array $details): array
    {
        if (isset($details['bank_ifsc']) && is_string($details['bank_ifsc'])) {
            $details['bank_ifsc'] = strtoupper(trim($details['bank_ifsc']));
        }

        /** @var array<string, string> $validated */
        $validated = Validator::make($details, [
            'payout_method' => ['required', 'in:upi,bank'],
            'upi_id' => ['required_if:payout_method,upi', 'nullable', 'string', 'max:100', 'regex:/^[a-zA-Z0-9._-]{2,256}@[a-zA-Z][a-zA-Z0-9]{1,63}$/'],
            'bank_account_holder' => ['required_if:payout_method,bank', 'nullable', 'string', 'max:100', "regex:/^[A-Za-z][A-Za-z .'-]{1,99}$/"],
            'bank_account_number' => ['required_if:payout_method,bank', 'nullable', 'string', 'regex:/^\d{9,18}$/'],
            'bank_ifsc' => ['required_if:payout_method,bank', 'nullable', 'string', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'],
        ], [
            'upi_id.regex' => 'Enter a valid UPI ID, like name@bank.',
            'bank_account_number.regex' => 'Account number must be 9 to 18 digits.',
            'bank_ifsc.regex' => 'Enter a valid IFSC, like HDFC0001234.',
            'bank_account_holder.regex' => 'Enter the account holder name as on the bank account.',
        ])->validate();

        return $validated;
    }

    /**
     * Release the coupon share for these units using the Coupons partial-return rule.
     */
    protected function releaseCouponUnits(string $orderNumber, OrderItem $item, int $units, int $prior): void
    {
        $lineCoupon = (int) $item->coupon_discount_amount;
        if ($lineCoupon <= 0) {
            return;
        }

        $result = $this->couponRedemption->releaseCumulativeItemUnits(
            orderReference: $orderNumber,
            lineId: $item->listing_id ?? $item->id,
            unitsReturnedNow: $units,
            unitsReturnedPrior: $prior,
            totalUnits: (int) $item->qty,
            lineAllocatedDiscount: $lineCoupon,
        );

        if (! $result->success) {
            Log::warning('Coupon release for refunded units failed', [
                'order_number' => $orderNumber,
                'order_item_id' => $item->id,
                'error' => $result->errorMessage,
            ]);
        }
    }

    /**
     * The customer hears about paid and failed refunds; refund managers only about failures (something to act on).
     * Only masked payout details go out.
     */
    public function sendWaitingRefunds(string $orderId): int
    {
        $waiting = CustomerRefund::where('order_id', $orderId)
            ->where('status', RefundStatus::Pending->value)
            ->whereNull('gateway_refund_id')
            ->where('gateway_status', 'awaiting_capture')
            ->pluck('id');
        foreach ($waiting as $id) {
            $this->sendToOriginalMethodSafely((string) $id);
        }

        return $waiting->count();
    }

    protected function notify(CustomerRefund $refund): void
    {
        $refund->loadMissing('order');

        // The owner's alert (docs/prompts/order-alerts.md, R3)
        if (in_array($refund->status, [RefundStatus::Paid, RefundStatus::Failed], true)) {
            event(new CustomerRefundChanged($refund->id, $refund->status === RefundStatus::Paid ? CustomerRefundChanged::PAID : CustomerRefundChanged::FAILED));
        }

        $customer = User::find($refund->user_id);
        if ($customer?->email) {
            Mail::to($customer->email)->queue(new RefundStatusMail($refund));
        }

        if ($refund->status !== RefundStatus::Failed) {
            return;
        }

        try {
            $managers = Admin::permission(AdminPermissions::REFUNDS_MANAGE)->where('is_active', true)->get();
        } catch (PermissionDoesNotExist) {
            // Permissions not synced yet (fresh install): no refund managers to notify
            $managers = collect();
        }

        $managers->each(fn (Admin $admin) => Mail::to($admin->email)->queue(new RefundStatusMail($refund, forAdmin: true)));
    }

    protected function toDto(CustomerRefund $refund): CustomerRefundDto
    {
        return new CustomerRefundDto(
            id: $refund->id,
            sellerOrderId: $refund->seller_order_id,
            sourceType: $refund->source_type,
            sourceId: $refund->source_id,
            amountPaise: $refund->amount_paise,
            status: $refund->status,
            units: $refund->items->mapWithKeys(fn (CustomerRefundItem $item) => [$item->order_item_id => $item->units])->all(),
        );
    }
}
