<?php

namespace App\Payments\Contracts;

use App\Orders\Models\Order;
use App\Payments\DTOs\GatewayOrderDto;
use App\Payments\DTOs\GatewayPaymentDto;
use App\Payments\DTOs\GatewayRefundDto;
use App\Payments\DTOs\WebhookEventDto;
use App\Payments\Enums\PaymentMode;
use Illuminate\Http\Request;

/**
 * A gateway that takes the money at checkout (Razorpay, ...). Amounts are in paise.
 */
interface OnlinePaymentGatewayInterface extends PaymentGatewayInterface
{
    /**
     * Create the gateway's order for this amount; the customer pays against it. The receipt is our order number and the
     * notes are shown in the gateway's dashboard (never secrets).
     *
     * @param  array<string, string>  $notes
     * @param  int|null  $holdMinutes  hold the payment instead of capturing it, for this long at most (docs/prompts/hold-capture.md)
     */
    public function createOrder(string $receipt, array $notes, int $amountPaise, PaymentMode $mode, ?int $holdMinutes = null): GatewayOrderDto;

    /**
     * The public key the customer's checkout (the app's SDK or the browser script) opens with. Never the secret.
     */
    public function publicKey(PaymentMode $mode): ?string;

    /**
     * Options the gateway's checkout script needs in the browser (public key, gateway order id, ...). Never secrets.
     *
     * @return array<string, mixed>
     */
    public function checkoutOptions(Order $order, string $gatewayOrderId, int $amountPaise, PaymentMode $mode): array;

    /**
     * Script URL of the gateway's checkout, loaded on the pay page.
     */
    public function checkoutScriptUrl(): string;

    /**
     * Read the browser's return after paying. Null when the signature does not match the gateway order.
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifyReturn(string $gatewayOrderId, array $payload, PaymentMode $mode): ?string;

    /**
     * The gateway's current record of one payment.
     */
    public function fetchPayment(string $gatewayPaymentId, PaymentMode $mode): GatewayPaymentDto;

    /**
     * Payments made against one gateway order (to catch a payment whose webhook never arrived).
     *
     * @return list<GatewayPaymentDto>
     */
    public function fetchOrderPayments(string $gatewayOrderId, PaymentMode $mode): array;

    /**
     * Capture an authorised payment (when the gateway does not capture automatically).
     */
    public function capture(string $gatewayPaymentId, int $amountPaise, PaymentMode $mode): GatewayPaymentDto;

    /**
     * Refund all or part of a captured payment.
     */
    public function refund(string $gatewayPaymentId, int $amountPaise, string $reference, PaymentMode $mode): GatewayRefundDto;

    /**
     * Every payment the gateway recorded between these times (any status), oldest first.
     *
     * @return list<GatewayPaymentDto>
     */
    public function listPayments(\DateTimeInterface $from, \DateTimeInterface $to, PaymentMode $mode): array;

    /**
     * The gateway's current record of one refund.
     */
    public function fetchRefund(string $gatewayRefundId, PaymentMode $mode): GatewayRefundDto;

    /**
     * Verify and read a webhook. Null when the signature is wrong or the event is not one we use.
     */
    public function parseWebhook(Request $request): ?WebhookEventDto;
}
