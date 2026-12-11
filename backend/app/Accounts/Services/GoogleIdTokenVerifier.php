<?php

namespace App\Accounts\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Checks a Google ID token from "Sign in with Google" in the app. Google's tokeninfo endpoint checks the signature
 * and expiry; here we check it was issued by Google, for one of our OAuth clients, and for a verified email.
 */
class GoogleIdTokenVerifier
{
    /**
     * Whether Google sign-in is set up on this server (GOOGLE_OAUTH_CLIENT_IDS).
     */
    public function enabled(): bool
    {
        return $this->clientIds() !== [];
    }

    /**
     * The Google account behind a valid token, or null when the token is invalid, expired, for another app, or its
     * email is not verified.
     *
     * @return array{sub: string, email: string, name: string|null}|null
     */
    public function verify(string $idToken): ?array
    {
        try {
            $response = Http::timeout(10)->acceptJson()->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $idToken]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if (! $response->ok()) {
            return null;
        }

        $claims = $response->json();
        if (! is_array($claims)) {
            return null;
        }

        $issuerOk = in_array($claims['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true);
        $audienceOk = in_array($claims['aud'] ?? null, $this->clientIds(), true);
        $notExpired = (int) ($claims['exp'] ?? 0) > now()->getTimestamp();
        $emailVerified = in_array($claims['email_verified'] ?? null, [true, 'true'], true);
        $email = EmailCodeService::normalize(is_string($claims['email'] ?? null) ? $claims['email'] : null);
        $sub = is_string($claims['sub'] ?? null) ? $claims['sub'] : '';

        if (! $issuerOk || ! $audienceOk || ! $notExpired || ! $emailVerified || ! $email || $sub === '') {
            return null;
        }

        $name = is_string($claims['name'] ?? null) && trim($claims['name']) !== '' ? trim($claims['name']) : null;

        return ['sub' => $sub, 'email' => $email, 'name' => $name];
    }

    /**
     * @return list<string>
     */
    protected function clientIds(): array
    {
        $ids = config('services.google.client_ids', []);

        return is_array($ids) ? array_values(array_filter(array_map('strval', $ids))) : [];
    }
}
