<?php

namespace App\Settlements\Commands;

use App\Settlements\Services\FeeInvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Khilauna's monthly GST tax invoices to sellers for its fees (docs/prompts/fee-invoices.md). Runs on the 1st for the
 * month before; without --apply it only reports.
 */
class IssueFeeInvoicesCommand extends Command
{
    protected $signature = 'settlements:fee-invoices {--month= : YYYY-MM (default: last month)} {--apply : Issue the invoices; without it only reports}';

    protected $description = 'Issue the platform\'s monthly fee invoices to sellers';

    public function handle(FeeInvoiceService $service): int
    {
        $tz = (string) config('settlements.timezone', 'Asia/Kolkata');
        $month = $this->option('month')
            ? CarbonImmutable::createFromFormat('Y-m-d', $this->option('month').'-01', $tz)
            : CarbonImmutable::now($tz)->subMonthNoOverflow();
        if ($month === null) {
            $this->error('Use --month=YYYY-MM.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');

        $rows = $service->issueForMonth($month, $apply);
        $this->table(['Seller', 'Status', 'Taxable', 'GST', 'Invoice'], array_map(fn (array $r) => [
            $r['seller_profile_id'], $r['status'], number_format($r['taxable'] / 100, 2), number_format($r['gst'] / 100, 2), $r['invoice_number'] ?? '',
        ], $rows));
        $this->info(($apply ? 'Done' : 'Dry run, nothing issued').' for '.$month->format('Y-m').': '.count($rows).' seller(s).');

        return self::SUCCESS;
    }
}
