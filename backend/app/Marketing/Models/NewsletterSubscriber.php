<?php

namespace App\Marketing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A visitor who asked for offers from the footer form. Only "subscribed" (confirmed by email) are sent to Brevo.
 *
 * @property int $id
 * @property string $email
 * @property string $status pending | subscribed | unsubscribed
 * @property string|null $confirm_token
 * @property string $source
 * @property int|null $user_id
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $unsubscribed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class NewsletterSubscriber extends Model
{
    public const PENDING = 'pending';

    public const SUBSCRIBED = 'subscribed';

    public const UNSUBSCRIBED = 'unsubscribed';

    protected $fillable = ['email', 'status', 'confirm_token', 'source', 'user_id', 'confirmed_at', 'unsubscribed_at'];

    protected $hidden = ['confirm_token'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'confirmed_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
