<x-email.layout title="Your seller application is approved" preheader="Your store is approved. Start selling today." audience="seller">
    <h1>Congratulations! Your seller application is approved.</h1>
    <p>Dear {{ $sellerProfile->user->name }},</p>
    <p>We are pleased to inform you that your application for store <strong>{{ $sellerProfile->store_name }}</strong> has been approved.</p>
    <p>You can now access your seller dashboard, manage your store profile, and start selling:</p>
    <x-email.button :href="route('seller.dashboard')">Go to Seller Dashboard</x-email.button>
    <p>Thank you for partnering with us!</p>
</x-email.layout>
