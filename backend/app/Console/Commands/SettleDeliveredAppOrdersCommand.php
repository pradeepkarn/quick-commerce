<?php

namespace App\Console\Commands;

use App\Models\CustomerOrder;
use App\Orders\Services\AppOrderInvoiceService;
use App\Settlements\Services\AppOrderSettlementService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Delivered app orders that are still missing a seller settlement or their GST invoices, for example because no fee
 * schedule was active when the rider delivered. Settles and invoices them; both steps are safe to repeat.
 */
class SettleDeliveredAppOrdersCommand extends Command
{
    protected $signature = 'settlements:settle-app-orders {--days=60 : Look at orders delivered in this many days}';

    protected $description = 'Settle sellers and issue GST invoices for delivered app orders that are missing them';

    public function handle(AppOrderSettlementService $settlements, AppOrderInvoiceService $invoices): int
    {
        $since = now()->subDays(max(1, (int) $this->option('days')));
        $settled = $invoiced = $failed = 0;

        CustomerOrder::query()
            ->where('status', 'delivered')
            ->where('delivered_at', '>=', $since)
            ->where(fn ($q) => $q
                ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('seller_order_settlements')->whereColumn('seller_order_settlements.order_id', 'customer_orders.id'))
                ->orWhereNotExists(fn ($i) => $i->selectRaw('1')->from('customer_order_invoices')->whereColumn('customer_order_invoices.customer_order_id', 'customer_orders.id')))
            ->orderBy('delivered_at')
            ->each(function (CustomerOrder $order) use ($settlements, $invoices, &$settled, &$invoiced, &$failed) {
                try {
                    $settled += count($settlements->settleDelivered($order)) > 0 ? 1 : 0;
                    $invoiced += count($invoices->issueForDelivered($order)) > 0 ? 1 : 0;
                } catch (Throwable $e) {
                    $failed++;
                    $this->warn("{$order->order_number}: {$e->getMessage()}");
                    report($e);
                }
            });

        $this->info("Settled {$settled}, invoiced {$invoiced}, failed {$failed} delivered app order(s).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
