<?php

namespace App\Billing\Services;

use App\Billing\Mail\SubscriptionInvoiceIssued;
use App\Billing\Models\MerchantSubscription;
use App\Billing\Models\SubscriptionInvoice;
use App\Models\InvoiceSequence;
use App\Models\SellerProfile;
use App\Sellers\Contracts\SellerTaxDetailsLookupInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * GST tax invoices for subscription charges: from the platform (ORIGINITEMS, config/invoices.php) to the merchant, who
 * can claim the GST as input tax credit. One per Razorpay payment, so replayed webhooks never issue a second one.
 */
class SubscriptionInvoiceService
{
    public const SERIES = 'subscription';

    public function __construct(private readonly SellerTaxDetailsLookupInterface $sellers) {}

    /**
     * @param  int  $grossPaise  what was paid, GST included
     */
    public function issue(MerchantSubscription $subscription, int $grossPaise, ?string $razorpayPaymentId, ?string $manualReference, ?CarbonInterface $periodStart, ?CarbonInterface $periodEnd): SubscriptionInvoice
    {
        if ($razorpayPaymentId !== null) {
            $existing = SubscriptionInvoice::query()->where('razorpay_payment_id', $razorpayPaymentId)->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        $rate = (float) config('billing.gst_rate', 18);
        $taxable = (int) round($grossPaise * 100 / (100 + $rate));
        $gst = $grossPaise - $taxable;
        $supplier = (array) config('invoices.platform');
        $recipient = $this->sellers->getSellerTaxDetails($subscription->merchant_id);
        $recipientState = (string) ($recipient->state ?? '');
        $interState = $recipientState !== '' && mb_strtolower(trim($recipientState)) !== mb_strtolower(trim((string) ($supplier['state'] ?? '')));
        $cgst = $interState ? 0 : intdiv($gst, 2);

        try {
            $invoice = DB::transaction(fn () => SubscriptionInvoice::query()->create([
                'merchant_subscription_id' => $subscription->id,
                'merchant_id' => $subscription->merchant_id,
                'number' => $this->nextNumber(now()),
                'plan_name' => $subscription->planName(),
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'taxable_paise' => $taxable,
                'cgst_paise' => $cgst,
                'sgst_paise' => $interState ? 0 : $gst - $cgst,
                'igst_paise' => $interState ? $gst : 0,
                'total_paise' => $grossPaise,
                'sac' => (string) config('billing.sac', '998315'),
                'gst_rate' => $rate,
                'supplier' => [
                    'legal_name' => (string) ($supplier['legal_name'] ?? ''),
                    'gstin' => (string) ($supplier['gstin'] ?? ''),
                    'address' => (string) ($supplier['address'] ?? ''),
                    'state' => (string) ($supplier['state'] ?? ''),
                ],
                'recipient' => [
                    'legal_name' => $recipient->legalName ?? 'Merchant',
                    'gstin' => $recipient?->gstin,
                    'address' => $recipient->address ?? '',
                    'state' => $recipientState,
                ],
                'razorpay_payment_id' => $razorpayPaymentId,
                'manual_reference' => $manualReference,
                'issued_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException $e) {
            // The same payment arriving twice at once
            $existing = $razorpayPaymentId !== null ? SubscriptionInvoice::query()->where('razorpay_payment_id', $razorpayPaymentId)->first() : null;
            if ($existing === null) {
                throw $e;
            }

            return $existing;
        }

        $email = SellerProfile::query()->find($subscription->merchant_id)?->user?->email;
        if (is_string($email) && $email !== '' && ! str_starts_with($email, 'deleted+')) {
            Mail::to($email)->queue(new SubscriptionInvoiceIssued($invoice));
        }

        return $invoice;
    }

    public static function financialYear(CarbonInterface $date): string
    {
        $local = $date->copy()->setTimezone('Asia/Kolkata');
        $start = (int) $local->format('n') >= 4 ? (int) $local->format('Y') : (int) $local->format('Y') - 1;

        return substr((string) $start, 2).substr((string) ($start + 1), 2);
    }

    private function nextNumber(CarbonInterface $date): string
    {
        $year = self::financialYear($date);
        InvoiceSequence::query()->firstOrCreate(['series' => self::SERIES, 'financial_year' => $year], ['last_sequence' => 0]);
        /** @var InvoiceSequence $sequence */
        $sequence = InvoiceSequence::query()->where('series', self::SERIES)->where('financial_year', $year)->lockForUpdate()->firstOrFail();
        $sequence->increment('last_sequence');

        return config('billing.invoice_prefix', 'SB').$year.'-'.str_pad((string) $sequence->last_sequence, 5, '0', STR_PAD_LEFT);
    }
}
