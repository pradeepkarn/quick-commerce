<x-email.layout title="New order received" :preheader="'New package for order #'.$sellerOrder->order->order_number" audience="seller">
    <h1>New order received!</h1>
    <p>You have received a new package for order <strong>#{{ $sellerOrder->order->order_number }}</strong> placed on <strong>@datetime($sellerOrder->placed_at)</strong>.</p>

    <x-email.panel>
        <p style="margin: 0 0 10px; font-weight: 700; color: {{ \App\Support\EmailTheme::GREEN }};">Package details</p>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="font-size: 13px; margin-bottom: 10px;">
            <tr>
                <th align="left" style="padding: 0 0 6px; color: {{ \App\Support\EmailTheme::MUTED }}; font-weight: 600; border-bottom: 1px solid #F1E6D0;">Item</th>
                <th align="center" style="padding: 0 0 6px; color: {{ \App\Support\EmailTheme::MUTED }}; font-weight: 600; border-bottom: 1px solid #F1E6D0;">Qty</th>
                <th align="right" style="padding: 0 0 6px; color: {{ \App\Support\EmailTheme::MUTED }}; font-weight: 600; border-bottom: 1px solid #F1E6D0;">Total</th>
            </tr>
            @foreach ($sellerOrder->items as $item)
                <tr>
                    <td style="padding: 8px 8px 8px 0; border-bottom: 1px solid #F6EEDD; vertical-align: top;">
                        <strong>{{ $item->title }}</strong>
                        @if ($item->variant_title)
                            <div style="font-size: 11px; color: {{ \App\Support\EmailTheme::MUTED }};">{{ $item->variant_title }}</div>
                        @endif
                        <div style="font-size: 11px; color: {{ \App\Support\EmailTheme::MUTED }};">SKU: {{ $item->sku }}</div>
                    </td>
                    <td align="center" style="padding: 8px 0; border-bottom: 1px solid #F6EEDD; vertical-align: top;">{{ $item->qty }}</td>
                    <td align="right" style="padding: 8px 0; border-bottom: 1px solid #F6EEDD; vertical-align: top; font-weight: 700; white-space: nowrap;">
                        ₹{{ number_format($item->line_total / 100) }}
                        @if (($item->coupon_discount_amount ?? 0) > 0)
                            <div style="font-size: 10px; color: {{ \App\Support\EmailTheme::LEAF_TEXT }}; font-weight: 400;">Promo: −₹{{ number_format($item->coupon_discount_amount / 100) }}</div>
                        @endif
                    </td>
                </tr>
            @endforeach
        </table>

        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
            <x-email.row label="Gross items total">₹{{ number_format(($sellerOrder->subtotal ?? $sellerOrder->grand_total) / 100) }}</x-email.row>
            @if (($sellerOrder->coupon_discount_total ?? 0) > 0)
                <x-email.row label="Platform promotion (not deducted from payout)" tone="saving">−₹{{ number_format($sellerOrder->coupon_discount_total / 100) }}</x-email.row>
            @endif
            <x-email.row label="Customer net payable" :strong="true" :divider="true">₹{{ number_format($sellerOrder->grand_total / 100) }}</x-email.row>
        </table>
        <p style="margin: 10px 0 0; font-size: 12px; font-weight: 700;">{{ $sellerOrder->order->payment_method->collectionNote((int) $sellerOrder->grand_total) }}</p>
        <p style="margin: 6px 0 0; font-size: 12px; color: {{ \App\Support\EmailTheme::MUTED }};">Items count: {{ $sellerOrder->items->count() }} ({{ $sellerOrder->items->sum('qty') }} units)</p>
    </x-email.panel>

    <x-email.button :href="$viewUrl">View in Seller Center</x-email.button>

    <x-email.note>Please confirm and pack this package promptly to meet dispatch timelines.</x-email.note>
</x-email.layout>
