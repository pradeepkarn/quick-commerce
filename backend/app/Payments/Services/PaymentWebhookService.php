<?php

namespace App\Payments\Services;

use App\Payments\Contracts\OnlinePaymentGatewayInterface;
use App\Payments\Contracts\SubscriptionWebhookHandlerInterface;
use App\Payments\Models\PaymentWebhook;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Throwable;

/**
 * A payment gateway's webhook: checked by the gateway's own signature, saved once per event id (so a repeat changes
 * nothing), then applied to the app order it is about (AppOrderPaymentService).
 */
class PaymentWebhookService
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly AppOrderPaymentService $payments,
    ) {}

    /**
     * Returns the HTTP status to answer with (4xx: rejected, 5xx: ask the gateway to send it again).
     */
    public function handle(string $gatewayCode, Request $request): int
    {
        if (! $this->gateways->has($gatewayCode)) {
            return 404;
        }
        $gateway = $this->gateways->get($gatewayCode);
        if (! $gateway instanceof OnlinePaymentGatewayInterface) {
            return 404;
        }

        $event = $gateway->parseWebhook($request);
        if ($event === null) {
            return 400;
        }

        try {
            $webhook = PaymentWebhook::firstOrCreate(
                ['gateway' => $gatewayCode, 'event_id' => $event->eventId],
                ['event_type' => mb_substr($event->type, 0, 60), 'payment_id' => $event->payment?->gatewayPaymentId, 'payload' => $event->payload],
            );
        } catch (UniqueConstraintViolationException) {
            return 200; // the same event arriving twice at once
        }
        if ($webhook->processed_at !== null) {
            return 200;
        }

        try {
            $handled = match (true) {
                str_starts_with($event->type, 'subscription.') => ! app()->bound(SubscriptionWebhookHandlerInterface::class)
                    || app(SubscriptionWebhookHandlerInterface::class)->handleSubscriptionEvent($event->type, $event->payload),
                $event->refund !== null => $this->payments->applyGatewayRefund($gatewayCode, $event->refund),
                $event->payment !== null => $this->payments->applyGatewayPayment($gatewayCode, $event->payment),
                default => true,
            };
        } catch (Throwable $e) {
            $webhook->update(['error' => mb_substr($e->getMessage(), 0, 500)]);
            report($e);

            return 500;
        }

        $webhook->update(['processed_at' => now(), 'error' => $handled ? null : (str_starts_with($event->type, 'subscription.') ? 'No merchant subscription for this event' : 'No app order for this payment')]);

        return 200;
    }
}
