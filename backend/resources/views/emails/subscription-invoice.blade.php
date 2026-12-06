<x-email.layout title="Your invoice {{ $invoice->number }}" preheader="Thank you for your payment." audience="seller">
    <h1>Thank you for your payment</h1>
    <p>We received ₹{{ number_format($invoice->total_paise / 100, 2) }} for your {{ $invoice->plan_name }} plan
        @if ($invoice->period_start && $invoice->period_end)
            ({{ $invoice->period_start->timezone('Asia/Kolkata')->format('j M') }} to {{ $invoice->period_end->timezone('Asia/Kolkata')->format('j M Y') }})
        @endif.
    </p>
    <p>Your GST tax invoice {{ $invoice->number }} is ready. You can claim the GST on it as input tax credit.</p>
    <x-email.button :href="route('seller.billing.invoices.show', $invoice->id)">View invoice</x-email.button>
</x-email.layout>
