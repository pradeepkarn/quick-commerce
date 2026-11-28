<x-email.layout title="Update on your seller application" preheader="Your seller application needs a few changes." audience="seller">
    <h1>Update on your seller application</h1>
    <p>Dear {{ $sellerProfile->user->name }},</p>
    <p>Thank you for your interest in becoming a seller with <strong>{{ $sellerProfile->store_name }}</strong>.</p>
    <p>After reviewing your submission, our team could not approve your application at this time due to the following reason:</p>
    <x-email.panel tone="warning">{{ $reason }}</x-email.panel>
    <p>You can review your submitted details, make the required corrections or upload fresh documents, and resubmit your application:</p>
    <x-email.button :href="route('seller.apply')">Update &amp; resubmit application</x-email.button>
</x-email.layout>
