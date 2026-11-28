<?php

namespace App\Alerts\Mail;

use App\Orders\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * One order event for the owner (docs/prompts/order-alerts.md, R3): what happened, the order's details and a link to
 * it in admin. No customer contact or payout details.
 */
class OrderAlertMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** An order deleted by admin before this was sent: drop it quietly. */
    public bool $deleteWhenMissingModels = true;

    /**
     * @param  array<string, string>  $details  shown after the order's own details (not "rows": a public property
     *                                          would replace the view's rows)
     */
    public function __construct(
        public Order $order,
        public string $headline,
        public array $details = [],
        public ?string $note = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->headline}: {$this->order->order_number} - ".brand_name());
    }

    public function content(): Content
    {
        $order = $this->order->loadMissing('user');

        return new Content(
            view: 'emails.order-alert',
            with: [
                'headline' => $this->headline,
                'note' => $this->note,
                'rows' => array_merge([
                    'Order' => $order->order_number,
                    'Total' => '₹'.number_format($order->grand_total / 100, 2),
                    'Payment' => $order->payment_method->label().' · '.$order->paymentLabel(),
                    'Customer' => (string) ($order->user->name ?? '—'),
                    'Placed' => format_datetime($order->placed_at ?? $order->created_at),
                ], $this->details),
                'adminUrl' => route('admin.orders.show', $order->id),
            ],
        );
    }
}
