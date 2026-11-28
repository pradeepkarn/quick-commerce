<x-email.layout :title="'Join the '.brand_name('admin').' team'" preheader="Set your password to access the admin panel." audience="admin">
    <h1>Welcome to the {{ brand_name('admin') }} team</h1>
    <p>Hello {{ $admin->name }},</p>
    <p>You have been invited to join the administrative team for <strong>{{ brand_name() }}</strong>.</p>
    <p>Please click the button below to set your password and activate your access:</p>
    <x-email.button :href="$setUrl">Set password &amp; access account</x-email.button>
    <x-email.note>This invitation link will expire in 24 hours.</x-email.note>
    <x-email.note>If you did not expect this invitation, you can safely ignore this email.</x-email.note>
</x-email.layout>
