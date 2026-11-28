<x-email.layout title="Your password was changed" preheader="Your password was changed by an administrator.">
    <h1>Security alert: password changed</h1>
    <p>Hello {{ $name }},</p>
    <p>Your password for <strong>{{ brand_name() }}</strong> ({{ $email }}) was recently changed by an administrator.</p>
    <p>For your security, any other active sessions have been logged out.</p>
    <x-email.note tone="alert">If you did not request or expect this change, please contact our support team immediately.</x-email.note>
</x-email.layout>
