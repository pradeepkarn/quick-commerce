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
 * @property int|null $updated_by_admin_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class AppTheme extends Model
{
    protected $table = 'app_themes';

    protected $fillable = [
        'primary_hex',
        'accent_hex',
        'header_style',
        'version',
        'is_active',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'is_active' => 'boolean',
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
