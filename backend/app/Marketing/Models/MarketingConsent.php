<?php

namespace App\Marketing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Proof of marketing consent: one row per answer, never edited.
 *
 * @property int $id
 * @property string $email
 * @property int|null $user_id
 * @property string $action opt_in | opt_out | pending | confirm
 * @property string $source signup | checkout | settings | footer | brevo | admin
 * @property string|null $ip
 * @property string|null $user_agent
 * @property Carbon|null $created_at
 */
class MarketingConsent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['email', 'user_id', 'action', 'source', 'ip', 'user_agent'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
