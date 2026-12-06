<?php

namespace App\Billing\Razorpay;

use App\Payments\Enums\PaymentMode;
use App\Payments\Services\PaymentSettingsService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Razorpay Subscriptions API (plans, subscriptions, invoices) with the same keys and test/live mode as order payments.
 * https://razorpay.com/docs/api/payments/subscriptions/
 */
class RazorpaySubscriptionsClient
{
    public const BASE_URL = 'https://api.razorpay.com/v1';

    public function __construct(private readonly PaymentSettingsService $settings) {}

    public function mode(): PaymentMode
    {
        return $this->settings->get()->mode;
    }

    public function isConfigured(?PaymentMode $mode = null): bool
    {
        $mode ??= $this->mode();

        return filled($this->keyId($mode)) && filled($this->keySecret($mode));
    }

    public function keyId(PaymentMode $mode): ?string
    {
        $value = config("payments.gateways.razorpay.{$mode->value}.key_id");

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** A monthly Razorpay plan; returns its id. The amount includes GST. */
    public function createPlan(PaymentMode $mode, string $name, int $amountPaise, string $description): string
    {
        $body = $this->json($this->client($mode)->post('/plans', [
            'period' => 'monthly',
            'interval' => 1,
            'item' => ['name' => mb_substr($name, 0, 100), 'amount' => $amountPaise, 'currency' => 'INR', 'description' => mb_substr($description, 0, 255)],
        ]), 'create the plan');

        return (string) $body['id'];
    }

    /**
     * @param  array<string, string>  $notes
     * @return array<string, mixed>
     */
    public function createSubscription(PaymentMode $mode, string $planId, int $totalCount, ?int $startAt, array $notes): array
    {
        return $this->json($this->client($mode)->post('/subscriptions', array_filter([
            'plan_id' => $planId,
            'total_count' => $totalCount,
            'customer_notify' => 1,
            'start_at' => $startAt,
            'notes' => $notes,
        ], fn ($v) => $v !== null)), 'create the subscription');
    }

    /** @return array<string, mixed> */
    public function fetchSubscription(PaymentMode $mode, string $id): array
    {
        return $this->json($this->client($mode)->get('/subscriptions/'.rawurlencode($id)), 'fetch the subscription');
    }

    /** @return array<string, mixed> */
    public function cancel(PaymentMode $mode, string $id, bool $atCycleEnd): array
    {
        return $this->json($this->client($mode)->post('/subscriptions/'.rawurlencode($id).'/cancel', ['cancel_at_cycle_end' => $atCycleEnd ? 1 : 0]), 'cancel the subscription');
    }

    /** @return list<array<string, mixed>> the subscription's invoices (one per charge) */
    public function invoices(PaymentMode $mode, string $subscriptionId): array
    {
        $body = $this->json($this->client($mode)->get('/invoices', ['subscription_id' => $subscriptionId, 'count' => 100]), 'list the invoices');

        return array_values(array_filter((array) ($body['items'] ?? []), 'is_array'));
    }

    /** Razorpay Checkout's signature for a subscription payment: HMAC-SHA256 of "{payment_id}|{subscription_id}". */
    public function verifyCheckout(PaymentMode $mode, string $paymentId, string $subscriptionId, string $signature): bool
    {
        $secret = $this->keySecret($mode);

        return $secret !== null && $signature !== '' && hash_equals(hash_hmac('sha256', $paymentId.'|'.$subscriptionId, $secret), $signature);
    }

    /** @return array<string, mixed> */
    private function json(Response $response, string $action): array
    {
        if ($response->failed()) {
            throw new RuntimeException("Razorpay could not {$action}: ".(string) ($response->json('error.description') ?? 'HTTP '.$response->status()));
        }

        /** @var array<string, mixed> */
        return (array) $response->json();
    }

    private function client(PaymentMode $mode): PendingRequest
    {
        if (! $this->isConfigured($mode)) {
            throw new RuntimeException("Razorpay {$mode->value} keys are not set.");
        }

        return Http::baseUrl(self::BASE_URL)
            ->withBasicAuth((string) $this->keyId($mode), (string) $this->keySecret($mode))
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->connectTimeout(10);
    }

    private function keySecret(PaymentMode $mode): ?string
    {
        $value = config("payments.gateways.razorpay.{$mode->value}.key_secret");

        return is_string($value) && $value !== '' ? $value : null;
    }
}
