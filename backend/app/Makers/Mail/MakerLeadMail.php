<?php

namespace App\Makers\Mail;

use App\Makers\Models\Maker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A maker signed up on /sell-handmade (docs/prompts/artisan-makers.md, A1): to the owner's alert addresses.
 */
class MakerLeadMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Maker $maker) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "New maker sign-up: {$this->maker->name} ({$this->maker->state}) - ".brand_name());
    }

    public function content(): Content
    {
        return new Content(view: 'emails.maker-lead', with: [
            'details' => array_filter([
                'Name' => $this->maker->name,
                'Group' => $this->maker->group_name,
                'Makes' => $this->maker->craft,
                'Where' => trim(($this->maker->district ? $this->maker->district.', ' : '').$this->maker->state),
                'Mobile' => $this->maker->mobile,
                'Photos' => count((array) $this->maker->photos) > 0 ? (string) count((array) $this->maker->photos) : null,
            ]),
            'adminUrl' => route('admin.makers.show', $this->maker),
        ]);
    }
}
