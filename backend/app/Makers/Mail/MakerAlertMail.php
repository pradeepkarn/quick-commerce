<?php

namespace App\Makers\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A maker alert for the owner (docs/prompts/artisan-makers.md, A3): what happened, its details and where to act.
 */
class MakerAlertMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, string>  $details
     */
    public function __construct(
        public string $headline,
        public array $details,
        public ?string $note,
        public string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->headline.' - '.brand_name());
    }

    public function content(): Content
    {
        return new Content(view: 'emails.maker-alert', with: ['rows' => $this->details, 'adminUrl' => $this->url]);
    }
}
