<?php

namespace App\Payments\DTOs;

use Carbon\CarbonInterface;

/**
 * What cancelling one package now would cost the customer (docs/prompts/cancellation-fee.md). Money in paise.
 */
readonly class CancellationFeeDto
{
    public function __construct(
        // Paid online and captured: the only case a fee can ever apply
        public bool $paidOnline,
        // The owner switched the fee on
        public bool $enabled,
        // Until when cancelling is free (null when not paid online)
        public ?CarbonInterface $freeUntil,
        // The fee if cancelled now (0 inside the window, switched off, or not paid online)
        public int $feePaise,
        // This package's share of the gateway charge, whether or not it is kept now
        public int $shareOfGatewayFeePaise,
        // Whether that charge is what the gateway reported (true) or worked out from the fallback percents
        public bool $feeReported,
        // What the customer paid for this package, and what they would get back if they cancelled now
        public int $paidPaise,
        public int $refundPaise,
    ) {}

    public function charged(): bool
    {
        return $this->feePaise > 0;
    }

    /** Free cancellation is still open (paid online, switched on, window not over). */
    public function insideWindow(CarbonInterface $now): bool
    {
        return $this->paidOnline && $this->enabled && $this->freeUntil !== null && $now->lessThan($this->freeUntil);
    }
}
