<?php

namespace App\Services;

use App\Models\Admin;
use App\Orders\Enums\SellerOrderStatus;
use App\Orders\Models\Order;
use App\Orders\Models\SellerOrder;
use App\Orders\Services\OrderService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Permanently deletes an order and every record that only exists for it (docs/prompts/order-admin-actions.md, O2).
 * Records elsewhere that mention it (support cases, reviews, visitor insights, the admin activity log) stay and show
 * "Order not available". A row in deleted_orders keeps what the order was.
 *
 * Works on table names, not models: it reaches across Orders, Shipping, Returns, Settlements, Payments and Coupons,
 * and must also find rows the hidden-orders scope leaves out.
 */
class AdminOrderDeletion
{
    /** Packages whose stock is still held: cancelled first, so the stock and coupon go back. Shipped goods have left. */
    private const STILL_HELD = [SellerOrderStatus::PendingPayment, SellerOrderStatus::Placed, SellerOrderStatus::Confirmed, SellerOrderStatus::Packed];

    public function __construct(private readonly OrderService $orders) {}

    /**
     * Why this order can't be deleted, or null when it can.
     */
    public function blocker(Order $order): ?string
    {
        $sellerOrderIds = DB::table('seller_orders')->where('order_id', $order->id)->pluck('id');

        $paidOut = DB::table('seller_ledger_entries')->whereIn('seller_order_id', $sellerOrderIds)->whereNotNull('payout_id')->exists()
            || DB::table('seller_order_settlements')->whereIn('seller_order_id', $sellerOrderIds)->whereNotNull('payout_id')->exists();

        return $paidOut
            ? 'The seller has already been paid for this order in a payout, so deleting it would break that payout. Archive it instead.'
            : null;
    }

    /**
     * @return array<string, int> rows removed per table
     */
    public function delete(Order $order, Admin $admin, string $typedOrderNumber, string $reason): array
    {
        if (! $admin->isSuperAdmin()) {
            throw new DomainException('Only a super admin can delete an order.');
        }
        if (trim($typedOrderNumber) !== $order->order_number) {
            throw new DomainException('Type the order number exactly to confirm.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException('Give a reason for deleting the order.');
        }
        if ($blocker = $this->blocker($order)) {
            throw new DomainException($blocker);
        }

        $this->releaseHeldStock($order, $admin, $reason);
        $order = Order::includingHiddenOrders()->findOrFail($order->id);

        $ids = $this->collectIds($order);
        $files = $this->collectFiles($ids);
        $log = $this->snapshot($order, $ids);

        $removed = DB::transaction(function () use ($order, $ids, $log, $admin, $reason) {
            $removed = [];
            /** @param array<int, mixed> $values */
            $del = function (string $table, string $column, array $values) use (&$removed) {
                $values = array_values(array_filter($values, fn ($v) => $v !== null && $v !== ''));
                if ($values === []) {
                    return;
                }
                $count = DB::table($table)->whereIn($column, $values)->delete();
                if ($count > 0) {
                    $removed[$table] = ($removed[$table] ?? 0) + $count;
                }
            };

            // Records that stay but pointed at this order
            DB::table('support_tickets')->where('order_id', $order->id)->update(['order_id' => null, 'seller_order_id' => null]);
            DB::table('support_tickets')->whereIn('seller_order_id', $ids['seller_orders'])->update(['seller_order_id' => null]);
            DB::table('product_reviews')->whereIn('order_item_id', $ids['order_items'])->update(['order_item_id' => null]);
            DB::table('seller_orders')->whereIn('replacement_of_return_request_id', $ids['return_requests'])->whereNotIn('id', $ids['seller_orders'])->update(['replacement_of_return_request_id' => null]);
            DB::table('return_requests')->whereIn('replacement_seller_order_id', $ids['seller_orders'])->whereNotIn('id', $ids['return_requests'])->update(['replacement_seller_order_id' => null]);

            // Children before parents
            $del('undelivered_items', 'seller_order_id', $ids['seller_orders']);
            $del('platform_losses', 'seller_order_id', $ids['seller_orders']);
            $del('courier_claims', 'seller_order_id', $ids['seller_orders']);
            $del('rto_intake_reports', 'seller_order_id', $ids['seller_orders']);
            $del('return_request_items', 'return_request_id', $ids['return_requests']);
            $del('return_requests', 'id', $ids['return_requests']);
            $del('credit_note_items', 'credit_note_id', $ids['credit_notes']);
            $del('credit_notes', 'id', $ids['credit_notes']);
            $del('customer_refund_items', 'customer_refund_id', $ids['customer_refunds']);
            $del('customer_refunds', 'id', $ids['customer_refunds']);
            DB::table('shipments')->whereIn('id', $ids['shipments'])->update(['parent_shipment_id' => null]);
            $del('shipment_items', 'shipment_id', $ids['shipments']);
            $del('shipment_events', 'shipment_id', $ids['shipments']);
            $del('shipments', 'id', $ids['shipments']);
            $del('seller_ledger_entries', 'seller_order_id', $ids['seller_orders']);
            $del('seller_order_settlements', 'seller_order_id', $ids['seller_orders']);
            $del('order_item_fee_snapshots', 'seller_order_id', $ids['seller_orders']);
            $del('order_status_histories', 'seller_order_id', $ids['seller_orders']);
            $del('order_items', 'id', $ids['order_items']);
            $del('seller_orders', 'id', $ids['seller_orders']);
            $del('payment_webhooks', 'payment_id', $ids['payments']);
            $del('payments', 'id', $ids['payments']);
            $del('coupon_redemptions', 'order_reference', [$order->order_number]);
            $del('orders', 'id', [$order->id]);

            DB::table('deleted_orders')->insert($log + [
                'removed' => json_encode($removed),
                'reason' => mb_substr($reason, 0, 500),
                'deleted_by_admin_id' => $admin->id,
                'deleted_by_name' => $admin->name,
                'deleted_at' => now(),
            ]);

            return $removed;
        });

        // Files only after the rows are gone for good
        foreach ($files as $path) {
            try {
                Storage::disk('local')->delete($path);
            } catch (Throwable $e) {
                report($e);
            }
        }
        foreach ($ids['return_requests'] as $returnId) {
            Storage::disk('local')->deleteDirectory("return_photos/{$returnId}");
        }

        AdminActivityLogger::log('order.deleted', null, ['order_number' => $order->order_number, 'reason' => $reason, 'removed' => $removed], $admin);

        return $removed;
    }

    /** Puts stock and coupon back for packages that never left the seller (no refund, no emails). */
    protected function releaseHeldStock(Order $order, Admin $admin, string $reason): void
    {
        $held = SellerOrder::includingHiddenOrders()->with('items.variant', 'order')->where('order_id', $order->id)->get()
            ->filter(fn (SellerOrder $so) => in_array($so->status, self::STILL_HELD, true));

        foreach ($held as $sellerOrder) {
            $this->orders->cancelSellerOrder($sellerOrder, 'admin', (int) $admin->id, 'Order deleted: '.$reason, false);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function collectIds(Order $order): array
    {
        $sellerOrders = DB::table('seller_orders')->where('order_id', $order->id)->pluck('id')->values()->all();
        $pluck = fn (string $table, \Closure $where): array => DB::table($table)->where($where)->pluck('id')->unique()->values()->all();

        return [
            'seller_orders' => $sellerOrders,
            'order_items' => DB::table('order_items')->whereIn('seller_order_id', $sellerOrders)->pluck('id')->values()->all(),
            'shipments' => $pluck('shipments', fn ($q) => $q->where('order_id', $order->id)->orWhereIn('seller_order_id', $sellerOrders)),
            'customer_refunds' => $pluck('customer_refunds', fn ($q) => $q->where('order_id', $order->id)->orWhereIn('seller_order_id', $sellerOrders)),
            'return_requests' => $pluck('return_requests', fn ($q) => $q->where('order_id', $order->id)->orWhereIn('seller_order_id', $sellerOrders)),
            'credit_notes' => $pluck('credit_notes', fn ($q) => $q->where('order_id', $order->id)->orWhereIn('seller_order_id', $sellerOrders)),
            'payments' => DB::table('payments')->where('order_id', $order->id)->pluck('id')->values()->all(),
        ];
    }

    /**
     * Private files that belong to this order: shipping labels, manifests, return and RTO photos.
     *
     * @param  array<string, array<int, mixed>>  $ids
     * @return list<string>
     */
    protected function collectFiles(array $ids): array
    {
        $files = [];
        foreach (DB::table('shipments')->whereIn('id', $ids['shipments'])->get(['label_path', 'manifest_path']) as $s) {
            $files[] = $s->label_path;
            $files[] = $s->manifest_path;
        }
        foreach (DB::table('return_requests')->whereIn('id', $ids['return_requests'])->get(['photos', 'seller_report_photos']) as $r) {
            $files = [...$files, ...$this->paths($r->photos), ...$this->paths($r->seller_report_photos)];
        }
        foreach (DB::table('rto_intake_reports')->whereIn('seller_order_id', $ids['seller_orders'])->pluck('photos') as $photos) {
            $files = [...$files, ...$this->paths($photos)];
        }

        return array_values(array_unique(array_filter($files, fn ($p) => is_string($p) && $p !== '')));
    }

    /**
     * @return list<mixed>
     */
    private function paths(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : $json;

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * What the deletion log keeps.
     *
     * @param  array<string, array<int, mixed>>  $ids
     * @return array<string, mixed>
     */
    protected function snapshot(Order $order, array $ids): array
    {
        $packages = DB::table('seller_orders')->whereIn('id', $ids['seller_orders'])
            ->get(['id', 'seller_profile_id', 'seller_store_name', 'seller_gstin', 'status', 'invoice_number', 'invoice_date', 'grand_total'])
            ->map(fn ($so) => (array) $so)->all();
        $payments = DB::table('payments')->whereIn('id', $ids['payments'])
            ->get(['gateway', 'mode', 'gateway_order_id', 'gateway_payment_id', 'amount_paise', 'status', 'captured_at'])
            ->map(fn ($p) => (array) $p)->all();
        $customer = $order->user_id ? DB::table('users')->where('id', $order->user_id)->value('name') : null;

        return [
            'order_id' => (string) $order->id,
            'order_number' => $order->order_number,
            'user_id' => $order->user_id,
            'customer_name' => $customer,
            'status' => $order->status->value,
            'admin_state' => $order->admin_state,
            'payment_method' => $order->payment_method->value,
            'payment_status' => $order->payment_status->value,
            'grand_total' => (int) $order->grand_total,
            'placed_at' => $order->placed_at,
            'packages' => json_encode($packages),
            'payments' => json_encode($payments),
        ];
    }
}
