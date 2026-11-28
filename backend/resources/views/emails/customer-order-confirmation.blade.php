<x-email.layout title="Order confirmation" :preheader="'Order #'.$order->order_number.' is confirmed. Total ₹'.number_format($order->grand_total / 100)">
    <h1>Thank you for your order!</h1>
    <p>Your order <strong>#{{ $order->order_number }}</strong> has been confirmed and will be processed for fulfillment.</p>

    <x-email.panel>
        <p style="margin: 0 0 4px; font-weight: 700; color: {{ \App\Support\EmailTheme::GREEN }};">Order summary</p>
        <p style="margin: 0 0 10px; font-size: 13px; color: {{ \App\Support\EmailTheme::MUTED }};">Placed on @datetime($order->placed_at)</p>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
            <x-email.row label="Items total (MRP)">₹{{ number_format($order->items_mrp_total / 100) }}</x-email.row>
            @if (($order->discount_total ?? 0) > 0)
                <x-email.row label="Catalog savings" tone="saving">−₹{{ number_format($order->discount_total / 100) }}</x-email.row>
            @endif
            @if (($order->coupon_discount_total ?? 0) > 0)
                <x-email.row :label="'Coupon ('.$order->coupon_code.')'" tone="saving" :strong="true">−₹{{ number_format($order->coupon_discount_total / 100) }}</x-email.row>
            @endif
            <x-email.row label="Shipping charges" :tone="$order->delivery_fee === 0 ? 'saving' : null">{{ $order->delivery_fee === 0 ? 'Free' : '₹'.number_format($order->delivery_fee / 100) }}</x-email.row>
            <x-email.row label="You pay" :strong="true" :divider="true">₹{{ number_format($order->grand_total / 100) }}</x-email.row>
        </table>
        <p style="margin: 10px 0 0; font-size: 12px; color: {{ \App\Support\EmailTheme::MUTED }};">Payment method: {{ $order->payment_method->label() }}{{ $order->payment_method === \App\Orders\Enums\PaymentMethod::Online ? ' (paid)' : '' }}</p>
    </x-email.panel>

    @if ($cancelLine)
        <p style="font-size: 13px;">{{ $cancelLine }}</p>
    @endif

    <x-email.button :href="$viewUrl">Track your order</x-email.button>

    <x-email.note>If you have any questions, please contact our support team.</x-email.note>
</x-email.layout>
