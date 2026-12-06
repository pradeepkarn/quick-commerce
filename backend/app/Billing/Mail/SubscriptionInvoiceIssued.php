<?php

namespace App\Billing\Mail;

use App\Billing\Models\SubscriptionInvoice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SubscriptionInvoiceIssued extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public SubscriptionInvoice $invoice) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your '.brand_name().' invoice '.$this->invoice->number);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.subscription-invoice');
    }
}
