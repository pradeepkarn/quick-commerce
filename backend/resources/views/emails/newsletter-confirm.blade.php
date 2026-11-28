<x-email.layout :title="'Confirm your email'" preheader="One click to get offers and new arrivals.">
    <h1>Confirm your email</h1>
    <p>Someone (hopefully you) asked for offers and new arrivals from <strong>{{ brand_name() }}</strong> to be sent to this address.</p>
    <p>Please confirm by clicking the button below:</p>
    <x-email.button :href="$confirmUrl">Yes, send me offers</x-email.button>
    <x-email.note>This link works for 7 days. If you didn't ask for this, just ignore this email and you won't hear from us.</x-email.note>
    <x-email.note>You can unsubscribe at any time from the link in every offer email.</x-email.note>
</x-email.layout>
