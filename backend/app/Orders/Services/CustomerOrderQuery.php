<?php

namespace App\Orders\Services;

use App\Delivery\DeliveryDispatcher;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderInvoice;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Facades\URL;

class CustomerOrderQuery
{
    public function __construct(
        private readonly DeliveryDispatcher $dispatcher,
    ) {}

    /** @return CursorPaginator<int, CustomerOrder> */
    public function paginateForUser(User $user, mixed $encodedCursor): CursorPaginator
    {
        $cursor = is_string($encodedCursor) && strlen($encodedCursor) <= 512 ? Cursor::fromEncoded($encodedCursor) : null;
        if ($encodedCursor !== null && ! $cursor) {
            throw new HttpResponseException(response()->json([
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'Please check the highlighted fields.',
                    'fields' => ['cursor' => ['Invalid pagination cursor.']],
                ],
            ], 422));
        }

        return CustomerOrder::query()
            ->where('user_id', $user->id)
            ->with('items')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(20, ['*'], 'cursor', $cursor);
    }

    public function findForUser(User $user, string $id): CustomerOrder
    {
        $order = CustomerOrder::query()
            ->where('user_id', $user->id)
            ->whereKey($id)
            ->with('items')
            ->first();

        if (! $order) {
            throw new HttpResponseException(response()->json([
                'error' => ['code' => 'not_found', 'message' => 'Order not found.'],
            ], 404));
        }

        return $order;
    }

    /** @return list<array<string, mixed>> */
    public function invoices(CustomerOrder $order): array
    {
        return array_values(CustomerOrderInvoice::query()
            ->where('customer_order_id', $order->id)
            ->orderBy('kind')
            ->orderBy('invoice_number')
            ->get()
            ->map(fn (CustomerOrderInvoice $invoice) => [
                'id' => (string) $invoice->id,
                'kind' => $invoice->kind,
                'number' => $invoice->invoice_number,
                'date' => $invoice->invoice_date->toDateString(),
                'supplierName' => $invoice->supplier['legal_name'],
                'total' => $invoice->total,
                'url' => URL::temporarySignedRoute('app-invoices.show', now()->addDays(7), ['invoice' => $invoice->id]),
            ])
            ->all());
    }

    /** @return array<string, mixed> */
    public function tracking(CustomerOrder $order): array
    {
        $order->load('delivery.rider');
        $dest = $order->address_snapshot['location'] ?? ['lat' => 28.5706, 'lng' => 77.3261];
        $eta = in_array($order->status, ['delivered', 'cancelled', 'refunded'], true) ? null : 9;
        $rider = $order->delivery ? $this->dispatcher->trackingRider($order->delivery) : null;

        return [
            'orderId' => (string) $order->id,
            'status' => $order->status,
            'statusLabel' => OrderStateMachine::label((string) $order->status),
            'etaMinutes' => $eta,
            'store' => ['lat' => 28.5672, 'lng' => 77.3210],
            'destination' => ['lat' => (float) $dest['lat'], 'lng' => (float) $dest['lng']],
            'rider' => $rider,
        ];
    }
}
