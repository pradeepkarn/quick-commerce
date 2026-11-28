<?php

namespace App\Alerts;

use App\Alerts\Mail\OrderAlertMail;
use App\Alerts\Models\OrderAlertSetting;
use App\Orders\Models\Order;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The owner's order alerts by email (docs/prompts/order-alerts.md, R3): one email per event to the addresses set in
 * Admin → Settings → Email, for the kinds switched on there. Customer and seller emails are separate and unchanged.
 */
class OrderAlerts
{
    public const MAX_RECIPIENTS = 5;

    /** kind => what admin sees next to its switch */
    public const KINDS = [
        'new_order' => 'New orders (paid online, or cash on delivery)',
        'cancelled' => 'Orders or packages cancelled',
        'refund' => 'Refunds: needs action, customer refund details, paid, failed',
        'return' => 'Returns requested',
        'delivery' => 'Delivery failed, or returned to the seller (RTO)',
        // Shown only while the artisan makers module is on (docs/prompts/artisan-makers.md)
        'makers' => 'Makers: new sign-ups, purchase orders, QC failures, payments due',
    ];

    /**
     * @param  array<string, string>  $rows  label => value, shown after the order's own details
     */
    public function send(string $kind, Order $order, string $headline, array $rows = [], ?string $note = null): void
    {
        $settings = OrderAlertSetting::current();
        $to = $settings->recipientList();
        if ($to === [] || ! $settings->wants($kind)) {
            return;
        }

        Mail::to($to)->queue(new OrderAlertMail($order, $headline, $rows, $note));
    }

    /**
     * Email addresses from what admin typed (commas, spaces or new lines), each once, checked.
     *
     * @return list<string>
     *
     * @throws ValidationException
     */
    public static function parseRecipients(string $text): array
    {
        $list = array_values(array_unique(array_filter(array_map(
            fn (string $e) => strtolower(trim($e)),
            preg_split('/[\s,;]+/', $text) ?: [],
        ))));

        Validator::make(['recipients' => $list], [
            'recipients' => ['array', 'max:'.self::MAX_RECIPIENTS],
            'recipients.*' => ['email', 'max:190'],
        ], [
            'recipients.max' => 'Up to '.self::MAX_RECIPIENTS.' addresses.',
            'recipients.*.email' => ':input is not an email address.',
        ])->validate();

        return $list;
    }
}
