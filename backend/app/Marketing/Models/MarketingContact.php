<?php

namespace App\Marketing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Where one email stands in Brevo.
 *
 * @property int $id
 * @property string $email
 * @property string $status pending | synced | unsubscribed | failed
 * @property Carbon|null $synced_at
 * @property string|null $last_error
 * @property int $attempts
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class MarketingContact extends Model
{
    public const PENDING = 'pending';

    public const SYNCED = 'synced';

    public const UNSUBSCRIBED = 'unsubscribed';

    public const FAILED = 'failed';

    protected $fillable = ['email', 'status', 'synced_at', 'last_error', 'attempts'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['synced_at' => 'datetime', 'attempts' => 'integer'];
    }
}
