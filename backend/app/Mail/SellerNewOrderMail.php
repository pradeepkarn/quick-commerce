<?php

namespace App\Mail;

use App\Orders\Models\SellerOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SellerNewOrderMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** An order hidden or deleted by admin before this was sent: drop it quietly. */
    public bool $deleteWhenMissingModels = true;

    /**
     * Create a new message instance.
     */
    public function __construct(
        public SellerOrder $sellerOrder,
    ) {}

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'New Order Received: #'.$this->sellerOrder->order->order_number,
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.seller-new-order',
            with: [
                'sellerOrder' => $this->sellerOrder,
                'viewUrl' => route('seller.orders.show', ['sellerOrder' => $this->sellerOrder->id]),
            ],
        );
    }
}
