<?php

use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\PhoneAuth\Exceptions\OtpThrottledException;
use App\PhoneAuth\Services\PhoneOtpService;
use App\Support\CustomerSignIn;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Sign in or sign up with a mobile number and a one-time code. Existing customers are signed in; a new number
 * creates a customer account after a name (and, optionally, an email).
 */
new #[Layout('layouts.auth')] #[Title('Continue with mobile number')] class extends Component {
    use ProfileValidationRules;

    /** Minutes a verified number may be used to finish creating an account */
    public const VERIFIED_FOR_MINUTES = 10;

    public string $phone = '';

    public string $code = '';

    public string $name = '';

    public string $email = '';

    public bool $remember = true;

    /** Inside the Log in / Sign up page, which shows its own heading and email option */
    #[Locked]
    public bool $embedded = false;

    /** 'phone', 'code' or 'details' */
    #[Locked]
    public string $step = 'phone';

    /** The normalised number the code was sent to */
    #[Locked]
    public string $sentTo = '';

    public function mount(PhoneOtpService $otp): void
    {
        abort_unless($otp->enabled(), 404);
    }

    public function sendCode(PhoneOtpService $otp): void
    {
        $this->resetErrorBag();
        $phone = PhoneOtpService::normalize($this->phone);

        if ($phone === null) {
            $this->addError('phone', __('Enter a 10-digit Indian mobile number.'));

            return;
        }

        if ($this->deliver($otp, $phone, 'phone')) {
            $this->sentTo = $phone;
            $this->code = '';
            $this->step = 'code';
        }
    }

    public function resendCode(PhoneOtpService $otp): void
    {
        $this->resetErrorBag();

        if ($this->sentTo !== '' && $this->deliver($otp, $this->sentTo, 'code')) {
            $this->code = '';
            session()->flash('otp-status', __('A new code is on its way.'));
        }
    }

    public function changeNumber(): void
    {
        $this->resetErrorBag();
        $this->step = 'phone';
        $this->code = '';
    }

    public function verifyCode(PhoneOtpService $otp): void
    {
        $this->resetErrorBag();
        abort_unless($this->step === 'code' && $this->sentTo !== '', 400);

        if (! preg_match('/^\d{'.(int) config('sms.otp_length').'}$/', trim($this->code))) {
            $this->addError('code', __('Enter the :digits-digit code.', ['digits' => config('sms.otp_length')]));

            return;
        }

        if (! $otp->verify($this->sentTo, $this->code)) {
            $this->addError('code', $otp->hasPendingCode($this->sentTo)
                ? __('That code is not right. Check the SMS and try again.')
                : __('That code has expired or had too many wrong tries. Ask for a new one.'));

            return;
        }

        $user = User::where('phone', $this->sentTo)->first();
        if ($user) {
            $this->signIn($user);

            return;
        }

        // A new number: remember it was verified, then ask for a name
        session()->put('phone_login.verified', ['phone' => $this->sentTo, 'until' => now()->addMinutes(self::VERIFIED_FOR_MINUTES)->getTimestamp()]);
        $this->step = 'details';
    }

    public function createAccount(): void
    {
        abort_unless($this->step === 'details', 400);

        $verified = session('phone_login.verified');
        if (! is_array($verified) || $verified['phone'] !== $this->sentTo || $verified['until'] < now()->getTimestamp()) {
            $this->step = 'phone';
            $this->addError('phone', __('That took too long. Please verify your number again.'));

            return;
        }

        $validated = $this->validate([
            'name' => $this->nameRules(),
            'email' => $this->emailRules(null, required: false),
        ]);

        [$user, $created] = DB::transaction(function () use ($validated) {
            // Someone may have claimed the number in the meantime
            if ($existing = User::where('phone', $this->sentTo)->lockForUpdate()->first()) {
                return [$existing, false];
            }

            $user = User::create([
                'name' => trim($validated['name']),
                'email' => filled($validated['email'] ?? null) ? $validated['email'] : null,
                'phone' => $this->sentTo,
                // They sign in with codes; a password can be set later from an email reset
                'password' => Hash::make(Str::random(40)),
            ]);
            $user->forceFill(['phone_verified_at' => now()])->save();

            // Reload so database defaults (is_active) are on the model
            return [$user->fresh(), true];
        });

        if ($created) {
            event(new Registered($user));
        }

        $this->signIn($user);
    }

    /**
     * Sign the customer in, through the two-factor challenge when they turned it on.
     */
    protected function signIn(User $user): void
    {
        try {
            $next = CustomerSignIn::complete($user, $this->remember);
        } catch (InvalidArgumentException $e) {
            $this->step = 'phone';
            $this->addError('phone', $e->getMessage());

            return;
        }

        if ($user->phone_verified_at === null) {
            $user->forceFill(['phone_verified_at' => now()])->save();
        }
        session()->forget('phone_login.verified');

        $this->redirect($next);
    }

    protected function deliver(PhoneOtpService $otp, string $phone, string $errorField): bool
    {
        try {
            $otp->send($phone, request()->ip());

            return true;
        } catch (OtpThrottledException|RuntimeException $e) {
            $this->addError($errorField, $e->getMessage());

            return false;
        }
    }
}; ?>

<div class="flex flex-col gap-6">
    @if ($step === 'phone')
        @unless ($embedded)
            <x-auth-header :title="__('Continue with mobile number')" :description="__('We will send a one-time code by SMS. New here? This creates your account.')" />
        @endunless

        <form wire:submit="sendCode" class="flex flex-col gap-6">
            <flux:input wire:model="phone" :label="__('Mobile number')" type="tel" inputmode="numeric" autocomplete="tel-national"
                        maxlength="16" placeholder="98765 43210" required autofocus data-test="phone-input"
                        :description="__('Indian mobile number; +91 is added for you.')" />
            @error('phone') <flux:text class="-mt-4 !text-red-600 dark:!text-red-400">{{ $message }}</flux:text> @enderror

            <flux:checkbox wire:model="remember" :label="__('Keep me signed in')" />

            <flux:button variant="primary" type="submit" class="w-full" data-test="send-code-button">
                {{ __('Send code') }}
            </flux:button>
        </form>
    @elseif ($step === 'code')
        <x-auth-header :title="__('Enter the code')" :description="__('Sent by SMS to +91 :phone', ['phone' => $sentTo])" />

        @if (session('otp-status'))
            <flux:text class="text-center !text-green-600 dark:!text-green-400">{{ session('otp-status') }}</flux:text>
        @endif

        <form wire:submit="verifyCode" class="flex flex-col gap-6">
            <flux:input wire:model="code" :label="__('One-time code')" type="text" inputmode="numeric" autocomplete="one-time-code"
                        maxlength="{{ config('sms.otp_length') }}" required autofocus class="tracking-[0.4em]" data-test="code-input" />
            @error('code') <flux:text class="-mt-4 !text-red-600 dark:!text-red-400">{{ $message }}</flux:text> @enderror

            <flux:button variant="primary" type="submit" class="w-full" data-test="verify-code-button">
                {{ __('Verify and continue') }}
            </flux:button>
        </form>

        <div class="flex items-center justify-between text-sm">
            <flux:link class="cursor-pointer" wire:click="changeNumber">{{ __('Change number') }}</flux:link>
            <flux:link class="cursor-pointer" wire:click="resendCode">{{ __('Resend code') }}</flux:link>
        </div>
    @else
        <x-auth-header :title="__('Almost done')" :description="__('+91 :phone is verified. Tell us your name to create your account.', ['phone' => $sentTo])" />

        <form wire:submit="createAccount" class="flex flex-col gap-6">
            <flux:input wire:model="name" :label="__('Full name')" type="text" required autofocus autocomplete="name" data-test="name-input" />
            <flux:input wire:model="email" :label="__('Email (optional)')" type="email" autocomplete="email"
                        :description="__('For order updates by email. You can add it later.')" />

            <flux:button variant="primary" type="submit" class="w-full" data-test="create-account-button">
                {{ __('Create account') }}
            </flux:button>
        </form>
    @endif

    @unless ($embedded)
        <div class="text-sm text-center text-zinc-600 dark:text-zinc-400">
            <flux:link :href="route('login')" wire:navigate>{{ __('Use email and password instead') }}</flux:link>
        </div>
    @endunless
</div>
