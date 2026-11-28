<x-email.layout title="Your business details were changed" preheader="Some details of your seller account were changed." audience="seller">
    <h1>Your business details were changed</h1>
    <p>Hello {{ $storeName }},</p>
    <p>These details of your seller account on <strong>{{ brand_name() }}</strong> were just changed:</p>
    <x-email.panel>
        @foreach ($labels as $label)
            &bull; {{ $label }}@if (! $loop->last)<br>@endif
        @endforeach
    </x-email.panel>
    <p>Orders you already have keep the details they were placed with. New orders use the new details.</p>
    @if ($bankChanged)
        <p>Your bank account changed, so payouts wait until our team has checked the new account.</p>
    @endif
    <x-email.note tone="alert">If you did not make this change, contact our support team immediately.</x-email.note>
</x-email.layout>
