<?php

namespace App\Makers;

use App\Alerts\Models\OrderAlertSetting;
use App\Makers\Mail\MakerAlertMail;
use App\Makers\Models\MakerPayoutChange;
use App\Makers\Models\MakerPurchaseOrder;
use App\Makers\Models\MakerSubmission;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The owner's maker alerts (docs/prompts/artisan-makers.md, A3), to the order-alert addresses when "Makers" is
 * ticked. Never stops what triggered it.
 */
class MakerAlerts
{
    public function purchaseOrderRaised(MakerPurchaseOrder $po): void
    {
        $po->loadMissing('maker', 'lines');
        $this->send("Purchase order {$po->number} for {$po->maker->name}", [
            'Maker' => trim($po->maker->name.($po->maker->group_name ? ' ('.$po->maker->group_name.')' : '')),
            'Mobile' => $po->maker->mobile,
            'Pieces' => $po->lines->map(fn ($l) => "{$l->qty} × {$l->title}")->implode(', '),
            'Khilauna buys for' => '₹'.number_format($po->total_paise / 100, 2),
        ], 'A customer ordered this maker\'s product. Ask them to make and send it to Faridabad, then update the purchase order.', route('admin.makers.purchase-orders.show', $po));
    }

    /** A4c: the maker marked it sent on their page */
    public function purchaseOrderSent(MakerPurchaseOrder $po): void
    {
        $po->loadMissing('maker', 'lines');
        $this->send("{$po->maker->name} sent {$po->number}", [
            'Pieces' => $po->lines->map(fn ($l) => "{$l->qty} × {$l->title}")->implode(', '),
            'Courier' => (string) $po->courier_name,
            'Tracking' => (string) ($po->tracking_number ?? '—'),
        ], 'Mark it received when it reaches Faridabad, then do the QC.', route('admin.makers.purchase-orders.show', $po));
    }

    /** A5c: the maker packed the customer's package and handed it to the courier */
    public function packageHandedOver(MakerPurchaseOrder $po): void
    {
        $po->loadMissing('maker', 'lines');
        $this->send("{$po->maker->name} handed {$po->number} to the courier", [
            'Pieces' => $po->lines->map(fn ($l) => "{$l->qty} × {$l->title}")->implode(', '),
        ], 'It ships from the maker to the customer. Check the courier picked it up; the purchase is booked when it ships.', route('admin.makers.purchase-orders.show', $po));
    }

    public function qcFailed(MakerPurchaseOrder $po): void
    {
        $po->loadMissing('maker');
        $this->send("QC failed: {$po->number}", [
            'Maker' => $po->maker->name,
            'Mobile' => $po->maker->mobile,
            'What failed' => (string) $po->qc_note,
        ], 'Nothing was bought. Ask the maker for a remake, or raise a new purchase order.', route('admin.makers.purchase-orders.show', $po));
    }

    public function paymentsDue(int $count, int $totalPaise): void
    {
        $this->send("{$count} maker payment(s) now due", [
            'Released today' => '₹'.number_format($totalPaise / 100, 2),
        ], 'The customers\' return windows have closed (or the 44-day limit was reached). Pay the makers and record each payment with its UTR.', route('admin.makers.index'));
    }

    /** A4b: a maker sent a product of their own for review */
    public function productSubmitted(MakerSubmission $submission): void
    {
        $submission->loadMissing('maker');
        $this->send("New product from {$submission->maker->name}: {$submission->title}", [
            'Maker' => $submission->maker->name,
            'They want to get' => '₹'.number_format((int) $submission->asked_payout_paise / 100, 2).' a piece',
            'Pieces a month' => (string) $submission->pieces_per_month,
        ], 'Check the photos and words, then set the market price, ask for changes or approve it.', route('admin.makers.products.show', $submission));
    }

    /** A live product's maker sent new words or photos: they wait in product QC as a pending edit */
    public function liveChangesSent(MakerSubmission $submission): void
    {
        $submission->loadMissing('maker');
        $this->send("Changes to a live product from {$submission->maker->name}: {$submission->title}", [
            'Maker' => $submission->maker->name,
            'Product' => '#'.$submission->product_id,
        ], 'It stays on sale. Approve or turn down the changes in product QC.', route('admin.makers.products.show', $submission));
    }

    /** A4b: the maker answered the market price */
    public function productAnswered(MakerSubmission $submission): void
    {
        $submission->loadMissing('maker');
        $this->send("{$submission->maker->name} answered the market price: {$submission->title}", [
            'Answer' => $submission->maker_choice === 'market' ? 'Accepted the market price' : 'Keeps their own payout',
        ], 'Approve it, or decide what to do.', route('admin.makers.products.show', $submission));
    }

    /** A4b: a higher payout (or a big cut) waits for the owner */
    public function payoutChangeWaiting(MakerPayoutChange $change): void
    {
        $change->loadMissing('maker');
        $this->send("Payout change waiting: {$change->maker->name}", [
            'Now' => '₹'.number_format($change->old_payout_paise / 100, 2),
            'They ask' => '₹'.number_format($change->new_payout_paise / 100, 2),
            'Customer price would be' => '₹'.number_format($change->new_price_paise / 100, 2),
        ], 'Approve or decline it in Makers → Products to review.', route('admin.makers.products.index'));
    }

    /**
     * @param  array<string, string>  $details
     */
    protected function send(string $headline, array $details, ?string $note, string $url): void
    {
        try {
            $settings = OrderAlertSetting::current();
            $to = $settings->recipientList();
            if ($to !== [] && $settings->wants('makers')) {
                Mail::to($to)->queue(new MakerAlertMail($headline, $details, $note, $url));
            }
        } catch (Throwable $e) {
            Log::warning('Maker alert skipped: '.$e->getMessage());
        }
    }
}
