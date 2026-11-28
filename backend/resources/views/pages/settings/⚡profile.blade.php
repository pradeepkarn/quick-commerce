<?php

use App\Concerns\ProfileValidationRules;
use App\Marketing\MarketingConsents;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Profile settings')] class extends Component {
    use ProfileValidationRules;

    public string $name = '';
    public string $email = '';

    // Offers by email (docs/prompts/brevo.md)
    public bool $marketingEmail = false;

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = (string) Auth::user()->email;
        $this->marketingEmail = (bool) Auth::user()->marketing_email;
    }

    /** The "Offers by email" switch saves at once. */
    public function updatedMarketingEmail(bool $value, MarketingConsents $consents): void
    {
        $user = Auth::user();
        if (blank($user->email)) {
            $this->marketingEmail = false;
            Flux::toast(variant: 'warning', text: __('Add your email address first.'));

            return;
        }

        $consents->setForUser($user, $value, 'settings');
        Flux::toast(variant: 'success', text: $value ? __('You will get offers by email.') : __('You will no longer get offers by email.'));
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        // A verified mobile number is enough to sign in, so those customers may leave email empty
        $validated = $this->validate($this->profileRules($user->id, emailRequired: $user->phone_verified_at === null));
        $validated['email'] = filled($validated['email'] ?? null) ? $validated['email'] : null;

        $user->fill($validated);

        $oldEmail = $user->getOriginal('email');
        $emailChanged = $user->isDirty('email');
        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        $user->save();

        // Offers follow the new address: the old one is unsubscribed in Brevo, the new one added
        if ($emailChanged && $user->marketing_email) {
            $consents = app(MarketingConsents::class);
            if (filled($oldEmail)) {
                $consents->queueSync((string) $oldEmail);
            }
            if (filled($user->email)) {
                $consents->queueSync((string) $user->email);
            } else {
                $consents->setForUser($user, false, 'settings');
                $this->marketingEmail = false;
            }
        }

        Flux::toast(variant: 'success', text: __('Profile updated.'));
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return Auth::user() instanceof MustVerifyEmail && ! Auth::user()->hasVerifiedEmail();
    }

    #[Computed]
    public function showDeleteUser(): bool
    {
        return ! Auth::user() instanceof MustVerifyEmail
            || (Auth::user() instanceof MustVerifyEmail && Auth::user()->hasVerifiedEmail());
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Profile settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Profile')" :subheading="__('Update your name and email address')">
        <form wire:submit="updateProfileInformation" class="my-6 w-full space-y-6">
            <flux:input wire:model="name" :label="__('Name')" type="text" required autofocus autocomplete="name" />

            @if (auth()->user()->phone_verified_at)
                <flux:input :label="__('Mobile number')" :value="'+91 '.auth()->user()->phone" disabled
                            :description="__('Verified. You can sign in with a one-time code sent to this number.')" />
            @endif

            <div>
                <flux:input wire:model="email" :label="__('Email')" type="email" :required="! auth()->user()->phone_verified_at" autocomplete="email"
                            :description="auth()->user()->phone_verified_at ? __('Optional. Order and support emails go here.') : null" />

                @if ($this->hasUnverifiedEmail)
                    <div>
                        <flux:text class="mt-4">
                            {{ __('Your email address is unverified.') }}

                            <flux:link class="text-sm cursor-pointer" wire:click.prevent="resendVerificationNotification">
                                {{ __('Click here to re-send the verification email.') }}
                            </flux:link>
                        </flux:text>

                        @if (session('status') === 'verification-link-sent')
                            <flux:text class="mt-2 font-medium !dark:text-green-400 !text-green-600">
                                {{ __('A new verification link has been sent to your email address.') }}
                            </flux:text>
                        @endif
                    </div>
                @endif
            </div>

            <flux:switch wire:model.live="marketingEmail" :label="__('Offers by email')"
                         :description="__('Offers and new arrivals now and then. Order and delivery emails come either way.')" data-test="settings-marketing-email" />

            <div class="flex items-center gap-4">
                <div class="flex items-center justify-end">
                    <flux:button variant="primary" type="submit" class="w-full" data-test="update-profile-button">
                        {{ __('Save') }}
                    </flux:button>
                </div>

            </div>
        </form>

        @if (auth()->user()?->support_allowed_at !== null)
            <div class="mt-10"><livewire:support-access /></div>
        @endif

        {{-- Deleting your own account is off until the request form exists (docs/prompts/support-sign-in.md); people can still ask --}}
        @if ($this->showDeleteUser && config('app.account_self_delete'))
            <livewire:pages::settings.delete-user-form />
        @elseif (! config('app.account_self_delete'))
            <p class="mt-10 text-sm text-zinc-600 dark:text-zinc-400" data-test="delete-account-ask">
                {{ __('Want your account deleted?') }}
                <a href="{{ route('support.create') }}" wire:navigate class="font-semibold text-zinc-900 underline dark:text-white">{{ __('Contact support') }}</a>
            </p>
        @endif
    </x-pages::settings.layout>
</section>
