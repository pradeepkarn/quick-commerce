<?php

namespace App\Services;

use App\Models\CustomerApiToken;
use App\Models\User;
use Illuminate\Support\Str;

class CustomerApiTokenService
{
    /** @return array{plain: string, record: CustomerApiToken} */
    public function issue(User $user, string $deviceName, string $app = CustomerApiToken::APP_CUSTOMER): array
    {
        $plain = Str::random(64);
        $ttlDays = max(1, (int) config('sprynt_api.tokens.ttl_days', 90));
        $record = CustomerApiToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plain),
            'device_name' => $deviceName,
            'app' => $app,
            'last_used_at' => now(),
            'expires_at' => now()->addDays($ttlDays),
        ]);

        return ['plain' => $plain, 'record' => $record];
    }

    public function findValid(string $plain): ?CustomerApiToken
    {
        $token = CustomerApiToken::query()
            ->with('user')
            ->where('token_hash', hash('sha256', $plain))
            ->first();

        if (! $token || $token->expires_at->isPast()) {
            $token?->delete();

            return null;
        }

        if (! $token->last_used_at || $token->last_used_at->lt(now()->subMinutes(5))) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        return $token;
    }
}
