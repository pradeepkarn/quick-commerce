<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Marketing\MarketingConsents;
use App\Models\User;
use App\Support\SignupGuard;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        // Bots, floods and fake details are refused before anything else (App\Support\SignupGuard)
        SignupGuard::check($input, request()->ip());

        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        $user = User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);

        SignupGuard::recordSignup(request()->ip());

        // Ticked "Email me offers" (docs/prompts/brevo.md). Unticked isn't recorded, so checkout asks once.
        if (filter_var($input['marketing_email'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            app(MarketingConsents::class)->setForUser($user, true, 'signup');
        }

        return $user;
    }
}
