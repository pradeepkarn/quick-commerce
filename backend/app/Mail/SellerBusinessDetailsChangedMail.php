<?php

namespace App\Mail;

use App\Models\SellerProfile;
use App\Sellers\Data\SellerBusinessDetails;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the seller which business details changed, so a change they did not make is noticed (above all the bank).
 */
class SellerBusinessDetailsChangedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  list<string>  $fields
     */
    public function __construct(
        public SellerProfile $sellerProfile,
        public array $fields,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your business details were changed - '.brand_name());
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.seller-business-details-changed',
            with: [
                'storeName' => $this->sellerProfile->store_name,
                'labels' => array_map(fn (string $f) => SellerBusinessDetails::label($f), $this->fields),
                'bankChanged' => array_intersect($this->fields, SellerBusinessDetails::BANK_FIELDS) !== [],
            ],
        );
    }
}
