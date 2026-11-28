<x-email.layout :title="$isPaid ? 'Refund paid' : 'Refund failed'" :preheader="'Order '.$orderNumber" :audience="$forAdmin ? 'admin' : 'customer'">
    @if ($isPaid)
        <h1>Refund paid</h1>
        <p>
            @if ($holdReleased)
                {{ $forAdmin ? 'The payment hold' : 'Your payment hold' }} of <strong>₹{{ $amount }}</strong> for order <strong>{{ $orderNumber }}</strong> was released.
                {{ $forAdmin ? 'It was never captured, so there is no refund to make.' : 'You were never charged for it: your bank gives the held amount back when the hold ends, usually within a few days.' }}
            @elseif ($forAdmin)
                A refund of <strong>₹{{ $amount }}</strong> for order <strong>{{ $orderNumber }}</strong> was marked as paid.
            @else
                We have sent your refund of <strong>₹{{ $amount }}</strong> for order <strong>{{ $orderNumber }}</strong>.
            @endif
        </p>
        @if ($feeKept)
            <p>The payment gateway charge of ₹{{ $feeKept }} was kept, because the order was cancelled after the free cancellation time.</p>
        @endif
        @unless ($holdReleased)
            <x-email.panel tone="success">
                @if ($toOriginal)
                    Refunded to: your original payment method<br>Reference: <strong>{{ $utr }}</strong>
                @else
                    Paid to: {{ $destination }}<br>Reference (UTR): <strong>{{ $utr }}</strong>
                @endif
            </x-email.panel>
        @endunless
        @if ($toOriginal)
            @unless ($forAdmin)
                <x-email.note>Banks can take 5–7 working days to show the refund in your account.</x-email.note>
            @endunless
        @endif
    @else
        <h1>Refund failed</h1>
        <p>
            @if ($forAdmin)
                The refund of <strong>₹{{ $amount }}</strong> for order <strong>{{ $orderNumber }}</strong> was marked as failed.
            @else
                We could not send your refund of <strong>₹{{ $amount }}</strong> for order <strong>{{ $orderNumber }}</strong>.
            @endif
        </p>
        <x-email.panel tone="warning">Reason: {{ $reason }}<br>Payout details on file: {{ $destination }}</x-email.panel>
        @unless ($forAdmin)
            <p>Please update your UPI ID or bank details from your order page and we will retry the refund.</p>
        @endunless
    @endif
</x-email.layout>
