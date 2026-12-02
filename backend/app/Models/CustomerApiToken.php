<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $token_hash
 * @property string $device_name
 * @property string $app
 * @property Carbon|null $last_used_at
 * @property Carbon $expires_at
 * @property-read User $user
 */
class CustomerApiToken extends Model
{
    public const APP_CUSTOMER = 'customer';

    public const APP_SELLER = 'seller';

    public const APP_RIDER = 'rider';

    /** @var list<string> */
    public const APPS = [
        self::APP_CUSTOMER,
        self::APP_SELLER,
        self::APP_RIDER,
    ];

    protected $fillable = [
        'user_id',
        'token_hash',
        'device_name',
        'app',
        'expires_at',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
