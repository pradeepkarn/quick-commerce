@php
    // Mobile number or email, one form at a time, when mobile login is on (SMS_LOGIN_ENABLED); email only otherwise
    $mobileLogin = app(\App\PhoneAuth\Services\PhoneOtpService::class)->enabled();
    // Back from a failed email login: show the email form again
    $tab = $mobileLogin && ! $errors->any() && ! old('email') ? 'mobile' : 'email';
@endphp

<x-layouts::auth :title="__('Log in')">
    <div class="flex flex-col gap-6" x-data="{ tab: '{{ $tab }}' }">
        @if ($mobileLogin)
            <x-auth-header :title="__('Log in or sign up')" :description="__('With your mobile number or email. New to us? A mobile number creates your account.')" />
        @else
            <x-auth-header :title="__('Log in to your account')" :description="__('Enter your email and password below to log in')" />
        @endif

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        @if ($mobileLogin)
            <x-auth-method-tabs />

            <div x-show="tab === 'mobile'" @if ($tab !== 'mobile') style="display: none" @endif>
                <livewire:pages::auth.phone-login embedded />
            </div>
        @endif

        <div class="flex flex-col gap-6" @if ($mobileLogin) x-show="tab === 'email'" @if ($tab !== 'email') style="display: none" @endif @endif>
            @if (\Laravel\Fortify\Features::canManagePasskeys())
                <x-passkey-verify />
            @endif

            <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-6">
                @csrf

                <!-- Email Address -->
                <flux:input
                    name="email"
                    :label="__('Email address')"
                    :value="old('email')"
                    type="email"
                    required
                    :autofocus="! $mobileLogin"
                    autocomplete="email"
                    placeholder="email@example.com"
                />

                <!-- Password -->
                <div class="relative">
                    <flux:input
                        name="password"
                        :label="__('Password')"
                        type="password"
                        required
                        autocomplete="current-password"
                        :placeholder="__('Password')"
                        viewable
                    />

                    @if (Route::has('password.request'))
                        <flux:link class="absolute top-0 text-sm end-0" :href="route('password.request')" wire:navigate>
                            {{ __('Forgot your password?') }}
                        </flux:link>
                    @endif
                </div>

                <!-- Remember Me -->
                <flux:checkbox name="remember" :label="__('Remember me')" :checked="old('remember')" />

                <div class="flex items-center justify-end">
                    <flux:button variant="primary" type="submit" class="w-full" data-test="login-button">
                        {{ __('Log in') }}
                    </flux:button>
                </div>
            </form>
        </div>

        @if (\App\Http\Controllers\Auth\GoogleLoginController::enabled())
            <div class="flex items-center gap-3 text-xs text-zinc-400"><span class="h-px flex-1 bg-zinc-200 dark:bg-zinc-700"></span>{{ __('or') }}<span class="h-px flex-1 bg-zinc-200 dark:bg-zinc-700"></span></div>
            <x-google-sign-in />
        @endif

        <div class="space-x-1 text-sm text-center rtl:space-x-reverse text-zinc-600 dark:text-zinc-400">
            <span>{{ __('Don\'t have an account?') }}</span>
            <flux:link :href="route('register')" wire:navigate>{{ __('Sign up') }}</flux:link>
        </div>
    </div>
</x-layouts::auth>
