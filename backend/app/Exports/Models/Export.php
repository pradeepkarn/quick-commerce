<?php

namespace App\Exports\Models;

use App\Exports\DTOs\ExportFilters;
use App\Exports\Enums\ExportStatus;
use App\Stores\Tenancy\BelongsToMerchant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One requested report file (docs/prompts/exports.md).
 *
 * @property string $id
 * @property int|null $seller_profile_id
 * @property string $requested_by_type
 * @property int $requested_by_id
 * @property string $report
 * @property array{from: string, to: string, options?: array<string, scalar|null>} $filters
 * @property ExportStatus $status
 * @property int|null $row_count
 * @property string|null $file_path
 * @property int|null $file_size
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $downloaded_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Export extends Model
{
    use BelongsToMerchant;
    use HasUlids;

    public const REQUESTED_BY_USER = 'user';

    public const REQUESTED_BY_ADMIN = 'admin';

    protected $table = 'exports';

    protected $fillable = [
        'seller_profile_id',
        'requested_by_type',
        'requested_by_id',
        'report',
        'filters',
        'status',
        'row_count',
        'file_path',
        'file_size',
        'error',
        'started_at',
        'finished_at',
        'expires_at',
        'downloaded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seller_profile_id' => 'integer',
            'requested_by_id' => 'integer',
            'filters' => 'array',
            'status' => ExportStatus::class,
            'row_count' => 'integer',
            'file_size' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
            'downloaded_at' => 'datetime',
        ];
    }

    public function exportFilters(): ExportFilters
    {
        return ExportFilters::fromArray($this->filters);
    }

    public function isDownloadable(): bool
    {
        return $this->status === ExportStatus::Ready && $this->file_path !== null;
    }

    /**
     * The name the seller's browser saves, e.g. "khilauna-settlements-2026-10-01-to-2026-10-31.csv".
     */
    public function downloadName(): string
    {
        $filters = $this->exportFilters();

        return sprintf('%s-%s-%s-to-%s.csv', str(brand_name())->slug(), $this->report, $filters->from->toDateString(), $filters->to->toDateString());
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForSeller(Builder $query, int $sellerProfileId): Builder
    {
        return $query->where('seller_profile_id', $sellerProfileId);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', ExportStatus::activeValues());
    }
}
