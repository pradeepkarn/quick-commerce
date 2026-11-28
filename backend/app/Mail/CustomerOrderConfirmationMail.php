<?php

namespace App\Mail;

use App\Orders\Models\Order;
use App\Payments\Services\CancellationFeeCalculator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CustomerOrderConfirmationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** An order hidden or deleted by admin before this was sent: drop it quietly. */
    public bool $deleteWhenMissingModels = true;

    /**
     * Create a new message instance.
     */
    public function __construct(
        public Order $order,
    ) {}

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Order Confirmed: #'.$this->order->order_number,
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.customer-order-confirmation',
            with: [
                'order' => $this->order,
                'viewUrl' => route('orders.show', ['order' => $this->order->order_number]),
                'cancelLine' => $this->cancelLine(),
            ],
        );
    }

    /**
     * For an order paid online while the cancellation fee is on: until when cancelling is free, and the rule
     * (docs/prompts/cancellation-fee.md). Null otherwise.
     */
    protected function cancelLine(): ?string
    {
        $calculator = app(CancellationFeeCalculator::class);
        $sellerOrder = $this->order->sellerOrders()->first();
        if ($calculator->policyLine() === null || $sellerOrder === null) {
            return null;
        }
        $fee = $calculator->forSellerOrder($sellerOrder);
        if (! $fee->paidOnline || $fee->freeUntil === null) {
            return null;
        }

        return 'Free cancellation until '.$fee->freeUntil->setTimezone((string) config('app.display_timezone', 'Asia/Kolkata'))->format('g:i A, j M Y')
            .'. After that, until your order is packed, the payment gateway charge is kept if you cancel.';
    }
}
