<?php

namespace App\Mail;

use App\Enquiries\Models\Enquiry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * To the team: a new bulk or corporate enquiry (docs/prompts/bulk-orders.md).
 */
class EnquiryReceivedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Enquiry $enquiry) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'New bulk enquiry '.$this->enquiry->reference.': '.$this->enquiry->quantity.' pieces - '.brand_name());
    }

    public function content(): Content
    {
        return new Content(view: 'emails.enquiry-received', with: [
            'enquiry' => $this->enquiry,
            'url' => route('admin.enquiries.show', $this->enquiry),
        ]);
    }
}
