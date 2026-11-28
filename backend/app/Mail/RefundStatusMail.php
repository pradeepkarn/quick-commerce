<?php

namespace App\Mail;

use App\Orders\Enums\RefundStatus;
use App\Orders\Models\CustomerRefund;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Refund paid or failed, to the customer or to refund managers. Payout details are only ever shown masked.
 */
class RefundStatusMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** An order hidden or deleted by admin before this was sent: drop it quietly. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public CustomerRefund $refund,
        public bool $forAdmin = false,
    ) {}

    public function envelope(): Envelope
    {
        $orderNumber = $this->refund->order->order_number;
        $subject = $this->refund->status === RefundStatus::Paid
            ? "Refund paid for order {$orderNumber}"
            : "Refund failed for order {$orderNumber}";

        return new Envelope(subject: $subject.' - '.brand_name());
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.refund-status',
            with: [
                'forAdmin' => $this->forAdmin,
                'isPaid' => $this->refund->status === RefundStatus::Paid,
                'orderNumber' => $this->refund->order->order_number,
                'amount' => number_format($this->refund->amount_paise / 100, 2),
                'holdReleased' => $this->refund->payout_method === CustomerRefund::METHOD_HOLD_RELEASED,
                'feeKept' => (int) $this->refund->cancellation_fee_paise > 0 ? number_format((int) $this->refund->cancellation_fee_paise / 100, 2) : null,
                'utr' => $this->refund->utr ?? $this->refund->gateway_refund_id,
                'toOriginal' => $this->refund->payout_method === CustomerRefund::METHOD_ORIGINAL && $this->refund->status === RefundStatus::Paid,
                'reason' => $this->refund->failure_reason,
                'destination' => $this->refund->payoutDestination(full: false),
            ],
        );
    }
}
