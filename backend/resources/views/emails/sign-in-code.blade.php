<x-email.layout title="Your sign-in code" preheader="Your {{ brand_name() }} sign-in code is {{ $code }}.">
    <h1>Your sign-in code</h1>
    <p>Enter this code in the {{ brand_name() }} app to sign in:</p>
    <p style="font-size: 28px; font-weight: bold; letter-spacing: 6px;">{{ $code }}</p>
    <p>It works once and expires in {{ $minutes }} minutes.</p>
    <x-email.note>If you did not try to sign in, you can ignore this email. Never share this code with anyone.</x-email.note>
</x-email.layout>
