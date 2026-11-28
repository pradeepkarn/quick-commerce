<?php

namespace App\Payments\Console;

use App\Payments\Services\HeldPaymentCapture;
use Illuminate\Console\Command;

/**
 * Hold, then capture (docs/prompts/hold-capture.md): captures held payments whose order was packed or that reached
 * "capture anyway after", and releases those whose every package was cancelled. Hourly; does nothing when no payment
 * is held.
 */
class CaptureHeldPaymentsCommand extends Command
{
    protected $signature = 'payments:capture-held';

    protected $description = 'Capture held online payments of packed orders (or due), release holds of cancelled orders';

    public function handle(HeldPaymentCapture $capture): int
    {
        $counts = $capture->run();
        $this->info("Captured {$counts['captured']}, released {$counts['released']}, failed {$counts['failed']}.");

        return self::SUCCESS;
    }
}
