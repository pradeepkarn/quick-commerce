<?php

namespace App\Branding\Models;

use App\Models\Admin;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $primary_hex
 * @property string $accent_hex
 * @property string $header_style
 * @property int $version
 * @property bool $is_active
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property int|null $updated_by_admin_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class AppTheme extends Model
{
    /** A scheduled theme has both dates; the normal theme has neither. */
    public function isScheduled(): bool
    {
        return $this->starts_at !== null;
    }

    protected $table = 'app_themes';

    protected $fillable = [
        'primary_hex',
        'accent_hex',
        'header_style',
        'version',
        'is_active',
        'starts_at',
        'ends_at',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'is_active' => 'boolean',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function updatedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }
}
