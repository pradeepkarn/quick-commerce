<?php

namespace App\Billing\Mail;

use App\Billing\Models\MerchantSubscription;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Billing emails to the owner: trial ending or ended, payment due, grace ending, selling paused, cancelled. */
class BillingNotice extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const SUBJECTS = [
        'trial_ending' => 'Your free trial ends soon',
        'trial_ended' => 'Your free trial has ended: choose a plan',
        'payment_due' => 'Your plan payment is due',
        'grace_ending' => 'Selling pauses tomorrow unless your plan is paid',
        'lapsed' => 'Selling is paused: your plan is unpaid',
        'cancelled' => 'Your subscription has ended',
    ];

    public function __construct(public MerchantSubscription $subscription, public string $kind) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: (self::SUBJECTS[$this->kind] ?? 'About your plan').' - '.brand_name());
    }

    public function content(): Content
    {
        return new Content(view: 'emails.billing-notice');
    }
}
