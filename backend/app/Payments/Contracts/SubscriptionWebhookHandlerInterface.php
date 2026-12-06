<?php

namespace App\Payments\Contracts;

/**
 * Razorpay "subscription.*" webhooks arrive on the payments endpoint (one webhook URL and secret); this hands them to
 * the module that owns subscriptions (App\Billing) without Payments knowing about it.
 */
interface SubscriptionWebhookHandlerInterface
{
    /**
     * @param  array<string, mixed>  $payload  the whole webhook body
     * @return bool false when the event is not about a known subscription
     */
    public function handleSubscriptionEvent(string $type, array $payload): bool;
}
