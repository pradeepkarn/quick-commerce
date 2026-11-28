<x-email.layout :title="'Welcome to '.brand_name()" preheader="Set your password to start shopping.">
    <h1>Welcome to {{ brand_name() }}!</h1>
    <p>Hello {{ $user->name }},</p>
    <p>An account has been created for you at <strong>{{ brand_name() }}</strong> by an administrator.</p>
    <p>Please click the button below to set your password and access your account:</p>
    <x-email.button :href="$setUrl">Set your password</x-email.button>
    <x-email.note>This link will expire in 24 hours.</x-email.note>
    <x-email.note>If you did not expect this email, please contact our support team.</x-email.note>
</x-email.layout>
