<?php

namespace App\CatalogImport\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $source
 * @property string $mode dry_run | apply
 * @property string $status running | completed | failed | rolled_back
 * @property array<string, mixed>|null $summary
 * @property string|null $error
 */
class CatalogImportRun extends Model
{
    public const MODE_DRY_RUN = 'dry_run';

    public const MODE_APPLY = 'apply';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_ROLLED_BACK = 'rolled_back';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'summary' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<CatalogImportEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(CatalogImportEntry::class, 'run_id');
    }
}
