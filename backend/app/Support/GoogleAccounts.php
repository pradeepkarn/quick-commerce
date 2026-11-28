<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * The customer a Google account signs into (docs/google-login.md), shared by "Continue with Google" and the One Tap
 * popup: the customer it was linked to, else the customer with the same verified email (linked now), else a new one.
 */
class GoogleAccounts
{
    /**
     * @return User|string the customer, or the message to show instead
     */
    public function resolve(string $googleId, string $email, ?string $name): User|string
    {
        $email = Str::lower(trim($email));
        if ($googleId === '' || $email === '') {
            return __('Your Google account has no verified email. Use your mobile number instead.');
        }

        $user = User::where('google_id', $googleId)->first();

        if (! $user && ($existing = User::whereRaw('LOWER(email) = ?', [$email])->first())) {
            // Linking an account whose email was never verified would let whoever registered it (and knows its
            // password) into the Google owner's account
            if ($existing->email_verified_at === null) {
                return __('An account with :email already exists. Log in with its password and verify your email first, or use your mobile number.', ['email' => $email]);
            }

            $existing->forceFill(['google_id' => $googleId])->save();
            $user = $existing;
        }

        if (! $user) {
            $user = DB::transaction(function () use ($name, $email, $googleId) {
                $user = User::create([
                    'name' => Str::limit(trim((string) ($name ?: Str::before($email, '@'))), 255, ''),
                    'email' => $email,
                    // They sign in with Google; a password can be set later from an email reset
                    'password' => Hash::make(Str::random(40)),
                ]);
                $user->forceFill(['google_id' => $googleId, 'email_verified_at' => now()])->save();

                return $user->fresh();
            });

            event(new Registered($user));
        }

        return $user;
    }

    /**
     * Checks a One Tap credential (a Google ID token) with Google: it must be for our client, from Google, not
     * expired, with a verified email. Returns its id, email and name, or null.
     *
     * @return array{id: string, email: string, name: string|null}|null
     */
    public function verifyIdToken(string $credential): ?array
    {
        $clientId = (string) config('services.google.client_id');
        if ($clientId === '' || $credential === '' || strlen($credential) > 4096) {
            return null;
        }

        try {
            $response = Http::timeout(8)->acceptJson()->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $credential]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        if (! $response->successful()) {
            return null;
        }

        $claims = $response->json();
        $verified = in_array($claims['email_verified'] ?? null, [true, 'true'], true);
        $issuerOk = in_array($claims['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true);
        $notExpired = (int) ($claims['exp'] ?? 0) > time();

        if (($claims['aud'] ?? null) !== $clientId || ! $issuerOk || ! $notExpired || ! $verified || blank($claims['sub'] ?? null) || blank($claims['email'] ?? null)) {
            return null;
        }

        return ['id' => (string) $claims['sub'], 'email' => (string) $claims['email'], 'name' => isset($claims['name']) ? (string) $claims['name'] : null];
    }
}
