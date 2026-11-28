@php
    // Mobile number or email, one form at a time, when mobile login is on (SMS_LOGIN_ENABLED); email only otherwise
    $mobileLogin = app(\App\PhoneAuth\Services\PhoneOtpService::class)->enabled();
    // Back from a failed email signup: show the email form again
    $tab = $mobileLogin && ! $errors->any() && ! old('email') ? 'mobile' : 'email';
@endphp

<x-layouts::auth :title="__('Register')">
    <div class="flex flex-col gap-6" x-data="{ tab: '{{ $tab }}' }">
        @if ($mobileLogin)
            <x-auth-header :title="__('Create your account')" :description="__('Sign up with your mobile number or email.')" />
        @else
            <x-auth-header :title="__('Create an account')" :description="__('Enter your details below to create your account')" />
        @endif

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        @if ($mobileLogin)
            <x-auth-method-tabs />

            <div x-show="tab === 'mobile'" @if ($tab !== 'mobile') style="display: none" @endif>
                <livewire:pages::auth.phone-login embedded />
            </div>
        @endif

        <form method="POST" action="{{ route('register.store') }}" class="flex flex-col gap-6"
              @if ($mobileLogin) x-show="tab === 'email'" @if ($tab !== 'email') style="display: none" @endif @endif>
            @csrf
            {{-- Sign-up bot checks (App\Support\SignupGuard): a field people never see, and when the form was shown --}}
            <div aria-hidden="true" style="position: absolute; left: -10000px; width: 1px; height: 1px; overflow: hidden;">
                <label for="signup-website">Website</label>
                <input type="text" id="signup-website" name="{{ \App\Support\SignupGuard::HONEYPOT }}" value="" tabindex="-1" autocomplete="off" />
            </div>
            <input type="hidden" name="{{ \App\Support\SignupGuard::STARTED }}" value="{{ \App\Support\SignupGuard::startToken() }}" />
            <!-- Name -->
            <flux:input
                name="name"
                :label="__('Name')"
                :value="old('name')"
                type="text"
                required
                :autofocus="! $mobileLogin"
                autocomplete="name"
                :placeholder="__('Full name')"
            />

            <!-- Email Address -->
            <flux:input
                name="email"
                :label="__('Email address')"
                :value="old('email')"
                type="email"
                required
                autocomplete="email"
                placeholder="email@example.com"
            />

            <!-- Password -->
            <flux:input
                name="password"
                :label="__('Password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Password')"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <!-- Confirm Password -->
            <flux:input
                name="password_confirmation"
                :label="__('Confirm password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Confirm password')"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            {{-- Offers by email: optional and unticked (docs/prompts/brevo.md) --}}
            <label class="flex items-start gap-2 text-sm text-zinc-600 dark:text-zinc-300">
                <input type="checkbox" name="marketing_email" value="1" @checked(old('marketing_email')) class="mt-0.5 size-4 rounded border-zinc-300" data-test="register-marketing-email" />
                <span>Email me offers and new arrivals from {{ brand_name() }}. Unsubscribe anytime.</span>
            </label>

            <div class="flex items-center justify-end">
                <flux:button type="submit" variant="primary" class="w-full" data-test="register-user-button">
                    {{ __('Create account') }}
                </flux:button>
            </div>
        </form>

        @if (\App\Http\Controllers\Auth\GoogleLoginController::enabled())
            <div class="flex items-center gap-3 text-xs text-zinc-400"><span class="h-px flex-1 bg-zinc-200 dark:bg-zinc-700"></span>{{ __('or') }}<span class="h-px flex-1 bg-zinc-200 dark:bg-zinc-700"></span></div>
            <x-google-sign-in />
        @endif

        <div class="space-x-1 rtl:space-x-reverse text-center text-sm text-zinc-600 dark:text-zinc-400">
            <span>{{ __('Already have an account?') }}</span>
            <flux:link :href="route('login')" wire:navigate>{{ __('Log in') }}</flux:link>
        </div>
    </div>
</x-layouts::auth>
