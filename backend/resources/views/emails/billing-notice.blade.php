@php
    $day = fn ($d) => $d?->timezone('Asia/Kolkata')->format('j M Y');
    $plan = $subscription->planName();
@endphp
<x-email.layout :title="App\Billing\Mail\BillingNotice::SUBJECTS[$kind] ?? 'About your plan'" preheader="About your {{ $plan }} plan" audience="seller">
    <h1>{{ App\Billing\Mail\BillingNotice::SUBJECTS[$kind] ?? 'About your plan' }}</h1>
    @switch($kind)
        @case('trial_ending')
            <p>Your free trial ends on {{ $day($subscription->trial_ends_at) }}. Choose a plan and set up UPI AutoPay or a card so your store keeps selling without a break. You won't be charged before the trial ends.</p>
            @break
        @case('trial_ended')
        @case('payment_due')
            <p>{{ $kind === 'trial_ended' ? 'Your free trial has ended.' : "Your {$plan} plan payment is due." }} Your store keeps selling until {{ $day($subscription->grace_ends_at) }}. Pay for a plan before then to avoid a pause.</p>
            @break
        @case('grace_ending')
            <p>Your store stops taking new orders on {{ $day($subscription->grace_ends_at) }} unless your plan is paid.</p>
            @break
        @case('lapsed')
            <p>Your stores are hidden from customers because your plan is unpaid. Orders already placed can still be packed and delivered, and your payouts continue. Pay for a plan to switch selling back on at once.</p>
            @break
        @case('cancelled')
            <p>Your subscription has ended and your stores are hidden from customers. You can choose a plan again any time to start selling.</p>
            @break
    @endswitch
    <x-email.button :href="route('seller.billing')">Go to Plan & Billing</x-email.button>
</x-email.layout>
