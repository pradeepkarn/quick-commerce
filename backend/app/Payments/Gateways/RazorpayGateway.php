<?php

namespace App\Payments\Gateways;

use App\Orders\Enums\PaymentMethod;
use App\Orders\Models\Order;
use App\Payments\Contracts\OnlinePaymentGatewayInterface;
use App\Payments\DTOs\GatewayOrderDto;
use App\Payments\DTOs\GatewayPaymentDto;
use App\Payments\DTOs\GatewayRefundDto;
use App\Payments\DTOs\WebhookEventDto;
use App\Payments\Enums\PaymentAttemptStatus;
use App\Payments\Enums\PaymentMode;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Razorpay Orders API + Standard Checkout (https://razorpay.com/docs/payments/payment-gateway/web-integration/standard/).
 * Called with Laravel Http (no SDK). Keys come from config/payments.php (.env).
 */
class RazorpayGateway implements OnlinePaymentGatewayInterface
{
    public const BASE_URL = 'https://api.razorpay.com/v1';

    /**
     * Webhook events this app acts on; others are acknowledged and ignored.
     */
    public const EVENTS = ['payment.authorized', 'payment.captured', 'payment.failed', 'order.paid'];

    public const REFUND_EVENTS = ['refund.processed', 'refund.failed'];

    public function code(): string
    {
        return 'razorpay';
    }

    public function label(): string
    {
        return 'Razorpay';
    }

    public function method(): PaymentMethod
    {
        return PaymentMethod::Online;
    }

    public function isOnline(): bool
    {
        return true;
    }

    public function isConfigured(PaymentMode $mode): bool
    {
        return filled($this->keyId($mode)) && filled($this->keySecret($mode)) && filled($this->webhookSecret());
    }

    public function createOrder(string $receipt, array $notes, int $amountPaise, PaymentMode $mode, ?int $holdMinutes = null): GatewayOrderDto
    {
        $body = [
            'amount' => $amountPaise,
            'currency' => 'INR',
            'receipt' => mb_substr($receipt, 0, 40),
            'notes' => $notes,
        ];
        if ($holdMinutes !== null) {
            // Hold, then capture: Razorpay keeps the payment authorised (no fee) until we capture it, and gives it back
            // to the customer by itself after this many minutes if we never do
            $body['payment'] = ['capture' => 'manual', 'capture_options' => ['manual_expiry_period' => $holdMinutes, 'refund_speed' => 'optimum']];
        }
        $data = $this->json($this->client($mode)->post('/orders', $body), 'create the payment');

        return new GatewayOrderDto((string) $data['id'], (int) $data['amount'], (string) ($data['currency'] ?? 'INR'));
    }

    public function checkoutOptions(Order $order, string $gatewayOrderId, int $amountPaise, PaymentMode $mode): array
    {
        /** @var array<string, mixed> $address */
        $address = (array) $order->delivery_address;

        return [
            'key' => $this->keyId($mode),
            'amount' => $amountPaise,
            'currency' => 'INR',
            'order_id' => $gatewayOrderId,
            'name' => (string) config('app.name'),
            'description' => 'Order '.$order->order_number,
            'prefill' => array_filter([
                'name' => $address['name'] ?? null,
                'email' => $order->user->email,
                'contact' => $address['phone'] ?? $order->user->phone,
            ]),
            'notes' => ['order_number' => $order->order_number],
            'theme' => ['color' => '#ea580c'],
        ];
    }

    public function publicKey(PaymentMode $mode): ?string
    {
        return $this->keyId($mode);
    }

    public function checkoutScriptUrl(): string
    {
        return 'https://checkout.razorpay.com/v1/checkout.js';
    }

    public function verifyReturn(string $gatewayOrderId, array $payload, PaymentMode $mode): ?string
    {
        $paymentId = $payload['razorpay_payment_id'] ?? null;
        $returnedOrderId = $payload['razorpay_order_id'] ?? null;
        $signature = $payload['razorpay_signature'] ?? null;

        if (! is_string($paymentId) || ! is_string($returnedOrderId) || ! is_string($signature) || $returnedOrderId !== $gatewayOrderId) {
            return null;
        }

        $expected = hash_hmac('sha256', $gatewayOrderId.'|'.$paymentId, (string) $this->keySecret($mode));

        return hash_equals($expected, $signature) ? $paymentId : null;
    }

    public function fetchPayment(string $gatewayPaymentId, PaymentMode $mode): GatewayPaymentDto
    {
        return $this->toPayment($this->json($this->client($mode)->get('/payments/'.rawurlencode($gatewayPaymentId)), 'check the payment'));
    }

    public function fetchOrderPayments(string $gatewayOrderId, PaymentMode $mode): array
    {
        $data = $this->json($this->client($mode)->get('/orders/'.rawurlencode($gatewayOrderId).'/payments'), 'check the payment');

        $payments = [];
        foreach ((array) ($data['items'] ?? []) as $item) {
            if (is_array($item)) {
                $payments[] = $this->toPayment($item);
            }
        }

        return $payments;
    }

    public function capture(string $gatewayPaymentId, int $amountPaise, PaymentMode $mode): GatewayPaymentDto
    {
        return $this->toPayment($this->json($this->client($mode)->post('/payments/'.rawurlencode($gatewayPaymentId).'/capture', [
            'amount' => $amountPaise,
            'currency' => 'INR',
        ]), 'capture the payment'));
    }

    public function refund(string $gatewayPaymentId, int $amountPaise, string $reference, PaymentMode $mode): GatewayRefundDto
    {
        $data = $this->json($this->client($mode)->post('/payments/'.rawurlencode($gatewayPaymentId).'/refund', [
            'amount' => $amountPaise,
            'speed' => 'normal',
            'receipt' => mb_substr($reference, 0, 40),
            'notes' => ['reference' => $reference],
        ]), 'refund the payment');

        return $this->toRefund($data);
    }

    public function listPayments(\DateTimeInterface $from, \DateTimeInterface $to, PaymentMode $mode): array
    {
        $payments = [];
        $pageSize = 100;

        // Razorpay pages with count/skip; stop at 50 pages (5,000 payments a day) to stay bounded
        for ($page = 0; $page < 50; $page++) {
            $data = $this->json($this->client($mode)->get('/payments', [
                'from' => $from->getTimestamp(),
                'to' => $to->getTimestamp(),
                'count' => $pageSize,
                'skip' => $page * $pageSize,
            ]), 'list payments');

            $items = (array) ($data['items'] ?? []);
            foreach ($items as $item) {
                if (is_array($item)) {
                    $payments[] = $this->toPayment($item);
                }
            }

            if (count($items) < $pageSize) {
                break;
            }
        }

        return array_reverse($payments);
    }

    public function fetchRefund(string $gatewayRefundId, PaymentMode $mode): GatewayRefundDto
    {
        return $this->toRefund($this->json($this->client($mode)->get('/refunds/'.rawurlencode($gatewayRefundId)), 'check the refund'));
    }

    public function parseWebhook(Request $request): ?WebhookEventDto
    {
        $secret = $this->webhookSecret();
        $signature = (string) $request->header('X-Razorpay-Signature', '');
        $body = $request->getContent();

        if (! filled($secret) || $signature === '' || ! hash_equals(hash_hmac('sha256', $body, (string) $secret), $signature)) {
            return null;
        }

        /** @var array<string, mixed>|null $payload */
        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            return null;
        }

        $type = (string) ($payload['event'] ?? '');
        $eventId = (string) $request->header('X-Razorpay-Event-Id', '');
        if ($eventId === '') {
            // Older webhooks have no id header; the payload hash is unique enough to stop repeats
            $eventId = 'sha256:'.hash('sha256', $body);
        }

        $entity = $payload['payload']['payment']['entity'] ?? null;
        $payment = is_array($entity) ? $this->toPayment($entity) : null;

        $refundEntity = $payload['payload']['refund']['entity'] ?? null;
        $refund = in_array($type, self::REFUND_EVENTS, true) && is_array($refundEntity) ? $this->toRefund($refundEntity) : null;

        return new WebhookEventDto($eventId, $type, in_array($type, self::EVENTS, true) ? $payment : null, $payload, $refund);
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function toRefund(array $entity): GatewayRefundDto
    {
        $status = match ((string) ($entity['status'] ?? '')) {
            'processed' => GatewayRefundDto::STATUS_PROCESSED,
            'failed' => GatewayRefundDto::STATUS_FAILED,
            default => GatewayRefundDto::STATUS_PENDING,
        };

        return new GatewayRefundDto(
            gatewayRefundId: (string) ($entity['id'] ?? ''),
            amountPaise: (int) ($entity['amount'] ?? 0),
            status: $status,
            gatewayPaymentId: isset($entity['payment_id']) ? (string) $entity['payment_id'] : null,
            error: isset($entity['error_description']) ? mb_substr((string) $entity['error_description'], 0, 300) : null,
        );
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function toPayment(array $entity): GatewayPaymentDto
    {
        $status = match (true) {
            // Never captured, given back by Razorpay when the hold ran out
            ($entity['status'] ?? '') === 'refunded' && ($entity['captured'] ?? true) === false => PaymentAttemptStatus::Expired,
            default => null,
        } ?? match ((string) ($entity['status'] ?? '')) {
            'authorized' => PaymentAttemptStatus::Authorized,
            // A refunded payment was captured first; refunds are tracked separately
            'captured', 'refunded' => PaymentAttemptStatus::Captured,
            'failed' => PaymentAttemptStatus::Failed,
            default => PaymentAttemptStatus::Created,
        };

        return new GatewayPaymentDto(
            gatewayPaymentId: (string) ($entity['id'] ?? ''),
            gatewayOrderId: isset($entity['order_id']) ? (string) $entity['order_id'] : null,
            status: $status,
            amountPaise: (int) ($entity['amount'] ?? 0),
            currency: (string) ($entity['currency'] ?? 'INR'),
            methodDetail: isset($entity['method']) ? mb_substr((string) $entity['method'], 0, 30) : null,
            failureReason: isset($entity['error_description']) ? mb_substr((string) $entity['error_description'], 0, 500) : null,
            // Razorpay fills these once the payment is captured: `fee` includes GST, `tax` is the GST part
            feePaise: is_numeric($entity['fee'] ?? null) ? (int) $entity['fee'] : null,
            taxPaise: is_numeric($entity['tax'] ?? null) ? (int) $entity['tax'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response, string $action): array
    {
        if ($response->failed()) {
            $message = (string) ($response->json('error.description') ?? 'HTTP '.$response->status());

            throw new RuntimeException("Razorpay could not {$action}: {$message}");
        }

        /** @var array<string, mixed> */
        return (array) $response->json();
    }

    private function client(PaymentMode $mode): PendingRequest
    {
        if (! filled($this->keyId($mode)) || ! filled($this->keySecret($mode))) {
            throw new RuntimeException("Razorpay {$mode->value} keys are not set.");
        }

        return Http::baseUrl(self::BASE_URL)
            ->withBasicAuth((string) $this->keyId($mode), (string) $this->keySecret($mode))
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->connectTimeout(10);
    }

    private function keyId(PaymentMode $mode): ?string
    {
        $value = config("payments.gateways.razorpay.{$mode->value}.key_id");

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function keySecret(PaymentMode $mode): ?string
    {
        $value = config("payments.gateways.razorpay.{$mode->value}.key_secret");

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function webhookSecret(): ?string
    {
        $value = config('payments.gateways.razorpay.webhook_secret');

        return is_string($value) && $value !== '' ? $value : null;
    }
}
