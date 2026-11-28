<?php

namespace App\Payments\DTOs;

readonly class GatewayRefundDto
{
    public const STATUS_PROCESSED = 'processed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_PENDING = 'pending';

    /**
     * @param  string  $status  pending, processed or failed
     */
    public function __construct(
        public string $gatewayRefundId,
        public int $amountPaise,
        public string $status,
        public ?string $gatewayPaymentId = null,
        public ?string $error = null,
        public ?string $gateway = null,
    ) {}

    public function withGateway(string $gateway): self
    {
        return new self($this->gatewayRefundId, $this->amountPaise, $this->status, $this->gatewayPaymentId, $this->error, $gateway);
    }

    public function isProcessed(): bool
    {
        return $this->status === self::STATUS_PROCESSED;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }
}
