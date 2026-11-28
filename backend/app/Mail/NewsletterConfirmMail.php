<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Asks a visitor who typed their email in the footer form to confirm it before any offer is sent (double opt-in,
 * docs/prompts/brevo.md).
 */
class NewsletterConfirmMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public string $token) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Please confirm: offers by email from '.brand_name());
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.newsletter-confirm',
            with: ['confirmUrl' => route('newsletter.confirm', $this->token)],
        );
    }
}
