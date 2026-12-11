<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The one-time code for email sign-in in the customer app. Sent straight away (not queued): the customer is waiting.
 */
class SignInCodeMail extends Mailable
{
    public function __construct(
        public string $code,
        public int $minutes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "{$this->code} is your ".brand_name().' sign-in code',
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.sign-in-code');
    }
}
