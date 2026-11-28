<?php

namespace App\Makers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Proof of a maker's consent given or withdrawn (docs/prompts/artisan-makers.md, A1). Never edited.
 *
 * @property int $id
 * @property int $maker_id
 * @property string $action given | withdrawn
 * @property string $channel web_form | phone_call | visit | whatsapp | paper
 * @property string|null $wording_version
 * @property string|null $language
 * @property string|null $wording
 * @property string|null $ip
 * @property string|null $user_agent
 * @property string|null $proof_path
 * @property int|null $recorded_by_admin_id
 * @property Carbon $created_at
 */
class MakerConsent extends Model
{
    public const UPDATED_AT = null;

    public const CHANNELS = [
        'web_form' => 'Sign-up page',
        'phone_call' => 'Phone call',
        'visit' => 'Visit in person',
        'whatsapp' => 'WhatsApp',
        'paper' => 'Signed paper form',
    ];

    protected $fillable = [
        'maker_id', 'action', 'channel', 'wording_version', 'language', 'wording', 'ip', 'user_agent', 'proof_path',
        'recorded_by_admin_id',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A consent record is never changed.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Maker, $this>
     */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(Maker::class);
    }
}
